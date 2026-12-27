<?php

namespace App\Services\Accounting;

use App\Models\BudgetLine;
use App\Models\DefaultAccountMapping;
use App\Models\ExpenseCategory;
use App\Models\IncomeCategory;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Which categories an income or expense may be recorded against, as on
 * paxhitestbed: only one that reaches a line of the Income & Expenditure
 * sheet. Money on any other shows on no line of the sheet at all.
 *
 * The heading comes from the line the category points at, never from the side
 * of the screen: an expense may be filed in the capital section. A line under
 * no heading, or under a retired one, stands on its own rather than vanish.
 * The mapping's own status is not looked at, nor does BudgetActualsService.
 *
 * A school that has no line on that side of the sheet has nothing to file
 * under, so nothing is refused there: the plain list of categories is used.
 */
class BudgetLineChoices
{
    public const INCOME = 'income';

    public const EXPENSE = 'expense';

    /** The group for lines filed under no heading. */
    public const NO_HEADING = 0;

    /** @var Collection<int, BudgetLine>|null */
    private ?Collection $lines = null;

    /** Is there a line on this side of the sheet that can carry money? */
    public function sheetInUse(string $type): bool
    {
        $sections = $type === self::INCOME ? [BudgetLine::SECTION_INCOME] : [BudgetLine::SECTION_EXPENDITURE, BudgetLine::SECTION_CAPITAL];

        return $this->lines()->contains(fn ($line) => $this->carriesMoney($line) && in_array($line->section, $sections, true));
    }

    /**
     * The headings with at least one usable category, in sheet order; the
     * lines under no heading come last.
     *
     * @param  Collection<int, array<string, mixed>>  $categories
     * @return Collection<int, array{id: int, label: string, count: int}>
     */
    public function headings(Collection $categories): Collection
    {
        return $categories->groupBy('heading_id')
            ->map(fn ($under, $id) => ['id' => (int) $id, 'code' => $under[0]['heading_code'], 'label' => $under[0]['heading_label'], 'count' => $under->count()])
            ->sortBy(fn ($h) => ($h['id'] === self::NO_HEADING ? '1' : '0').'|'.$h['code'])
            ->values();
    }

    /**
     * Every active category that reaches a line, with its heading and its line.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function categories(string $type): Collection
    {
        $reach = $this->mappings($type);

        return $this->active($type)->map(function ($category) use ($reach) {
            $line = $this->lines()->get((int) $reach->get($category->id)?->budget_line_id);
            if (! $line || ! $this->carriesMoney($line)) {
                return null;
            }
            $heading = $line->parent_id ? $this->lines()->get((int) $line->parent_id) : null;
            if ($heading && (! $heading->is_header || ! $heading->status)) {
                $heading = null;
            }

            return [
                'id' => $category->id,
                'title' => $category->title,
                'line' => $line->label,
                'line_code' => $line->code,
                'heading_id' => $heading?->id ?? self::NO_HEADING,
                'heading_code' => $heading?->code ?? '',
                'heading_label' => $heading?->label ?? __('Not filed under a heading'),
            ];
        })->filter()->sortBy([['heading_code', 'asc'], ['line_code', 'asc'], ['title', 'asc']])->values();
    }

    /** The line a category posts to, or null when it reaches none. */
    public function lineFor(string $type, mixed $categoryId): ?BudgetLine
    {
        $line = $this->lines()->get((int) $this->mappings($type)->get((int) $categoryId)?->budget_line_id);

        return $line && $this->carriesMoney($line) ? $line : null;
    }

    /**
     * The active categories that cannot be used, and why: said rather than
     * hidden, for a category that vanishes from a list is a support call.
     *
     * @return Collection<int, array{id: int, title: string, reason: string}>
     */
    public function unlinked(string $type): Collection
    {
        $reach = $this->mappings($type);

        return $this->active($type)
            ->map(fn ($category) => ($reason = $this->why($reach->get($category->id))) === null ? null
                : ['id' => $category->id, 'title' => $category->title, 'reason' => $reason])
            ->filter()->values();
    }

    /**
     * The rule itself; the lists on the form are only a convenience.
     * $original is the category already on the record: it stays allowed, so
     * one recorded before this rule can still be corrected.
     *
     * @throws ValidationException
     */
    public function refuseUnfiled(string $type, mixed $categoryId, mixed $original = null): void
    {
        if (($original !== null && (int) $categoryId === (int) $original) || ! $this->sheetInUse($type) || $this->lineFor($type, $categoryId)) {
            return;
        }

        throw ValidationException::withMessages(['category_id' => __(
            'That category is not filed under a budget line, so money recorded against it would appear on no line of the Income & Expenditure sheet. :reason File it under a line first.',
            ['reason' => $this->why($this->mappings($type)->get((int) $categoryId)) ?? '']
        )]);
    }

    /**
     * What the form needs for its two lists and to explain itself. $keep is
     * the category of the record being corrected, which stays selectable even
     * when it is not usable.
     *
     * @return array{in_use: bool, headings: Collection, categories: Collection, unlinked: Collection, kept: ?array}
     */
    public function formData(string $type, mixed $keep = null): array
    {
        $inUse = $this->sheetInUse($type);
        $categories = $inUse ? $this->categories($type)
            : $this->active($type)->map(fn ($c) => ['id' => $c->id, 'title' => $c->title, 'line' => null, 'heading_id' => self::NO_HEADING])->values();

        $kept = null;
        if ($keep && ! $categories->contains('id', (int) $keep) && $category = $this->model($type)::find($keep)) {
            $kept = ['id' => $category->id, 'title' => $category->title, 'reason' => $this->why($this->mappings($type)->get($category->id)) ?? ''];
        }

        return [
            'in_use' => $inUse,
            'headings' => $inUse ? $this->headings($categories) : collect(),
            'categories' => $categories,
            'unlinked' => $inUse ? $this->unlinked($type) : collect(),
            'kept' => $kept,
        ];
    }

    private function why(?DefaultAccountMapping $mapping): ?string
    {
        if (! $mapping?->budget_line_id) {
            return __('It points at no budget line yet.');
        }
        $line = $this->lines()->get((int) $mapping->budget_line_id);

        return match (true) {
            ! $line => __('The budget line it points at no longer exists.'),
            $line->is_header => __('It points at :line, which is a heading. A heading totals the lines beneath it and carries no money of its own.', ['line' => $line->label]),
            ! $line->status => __('The budget line it points at, :line, has been retired.', ['line' => $line->label]),
            default => null,
        };
    }

    private function carriesMoney(BudgetLine $line): bool
    {
        return ! $line->is_header && $line->status;
    }

    /** @return Collection<int, BudgetLine> */
    private function lines(): Collection
    {
        return $this->lines ??= BudgetLine::all()->keyBy('id');
    }

    /** @return Collection<int, DefaultAccountMapping> by category */
    private function mappings(string $type): Collection
    {
        return DefaultAccountMapping::where('mapping_type', $type)->whereNotNull('category_id')->get()->keyBy('category_id');
    }

    private function active(string $type): Collection
    {
        return $this->model($type)::where('status', true)->orderBy('title')->get();
    }

    /** @return class-string<IncomeCategory|ExpenseCategory> */
    private function model(string $type): string
    {
        return $type === self::INCOME ? IncomeCategory::class : ExpenseCategory::class;
    }
}
