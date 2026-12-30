<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Concerns\AuthorizesModule;
use App\Http\Controllers\Controller;
use App\Models\Form;
use App\Services\ReportCardPage;
use App\Support\CardLayout;
use App\Support\HouseWords;
use App\Support\LevelContext;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

/** Where the school arranges its report cards: what is on them, where, and in which words, with a sample beside it. */
class ReportCardLayoutController extends Controller implements HasMiddleware
{
    use AuthorizesModule;

    protected static string $access = 'school-settings';

    /** @return array<int, Middleware> */
    protected static function extraMiddleware(): array
    {
        return [static::can('school-settings.edit', ['edit', 'sample', 'update'])];
    }

    public function edit(Request $request)
    {
        $scopes = CardLayout::scopes();
        if ($scopes === []) {
            return redirect()->route('admin.settings.index')->with('error', __('There is no class yet. Add the classes first, then arrange their report cards.'));
        }
        // None asked for, or a class that has gone: the first of the level one works in.
        $scope = is_string($request->query('scope')) && isset($scopes[$request->query('scope')]) ? $request->query('scope')
            : (array_key_first(array_filter($scopes, fn ($s) => $s['form']->school_level === LevelContext::current())) ?? array_key_first($scopes));
        $form = $this->workIn($scopes[$scope]['form']);
        $cards = CardLayout::cardsFor($form);
        $card = in_array($request->query('card'), $cards, true) ? $request->query('card') : CardLayout::cardOf($form);
        $layout = $this->layoutOf($card, $scope, $form);

        $primary = $form->school_level === 'nursery_primary';
        $parts = CardLayout::parts($card, $primary);
        // The words the card prints when the school typed none, in the card's language.
        $screen = app()->getLocale();
        if ($layout['page']['language'] === 'section') {
            app()->setLocale($form->education_system === 'french' ? 'fr' : 'en');
        }
        $printed = CardLayout::parts($card, $primary);
        app()->setLocale($screen);

        return view('admin.report-card-layout.edit', [
            'scopes' => $scopes, 'scope' => $scope, 'form' => $form, 'cards' => $cards, 'card' => $card, 'layout' => $layout, 'parts' => $parts, 'printed' => $printed,
            'inUse' => CardLayout::cardOf($form), 'own' => CardLayout::isOwn($card, $scope),
            // What is arranged for the level does not reach a class that has its own.
            'apart' => $scopes[$scope]['class'] ? [] : array_values(array_map(fn ($s) => $s['form']->name, array_filter($scopes,
                fn ($s, $key) => $s['class'] && CardLayout::ofLevel($s['form']) === $scope && CardLayout::isOwn($card, $key), ARRAY_FILTER_USE_BOTH))),
            'others' => array_filter($scopes, fn ($s, $key) => $key !== $scope && in_array($card, CardLayout::cardsFor($s['form']), true), ARRAY_FILTER_USE_BOTH),
        ]);
    }

    /** The card as it would be with the layout on the screen, not kept yet. */
    public function sample(Request $request, ReportCardPage $page)
    {
        [$scope, $form, $card] = $this->asked($request);
        $layout = $request->validate(['layout' => ['required', 'array']])['layout'];

        return response($page->sample($this->workIn($form), $card, CardLayout::clean($card, $layout)));
    }

    public function update(Request $request)
    {
        [$scope, $form, $card, $scopes] = $this->asked($request);
        $back = redirect()->route('admin.report-card-layout.edit', ['scope' => $scope, 'card' => $card]);

        if ($request->boolean('original')) {
            CardLayout::keep($card, $scope, null);

            return $back->with('success', $scopes[$scope]['class']
                ? __(':class has the arrangement of its part of the school again.', ['class' => $form->name])
                : __('The card is as it was at the start.'));
        }

        $data = $request->validate(['layout' => ['required', 'json', 'max:60000'], 'also' => ['nullable', 'array'], 'also.*' => ['string', 'in:'.implode(',', array_keys($scopes))]]);
        $layout = json_decode($data['layout'], true);
        abort_unless(is_array($layout), 422);

        $kept = 0;
        foreach (array_unique([$scope, ...($data['also'] ?? [])]) as $for) {
            // A nursery report cannot be arranged as a card with marks.
            if (in_array($card, CardLayout::cardsFor($scopes[$for]['form']), true)) {
                CardLayout::keep($card, $for, $layout);
                $kept++;
            }
        }

        return $back->with('success', $kept > 1 ? __('Saved. Every card printed from now on is arranged this way, for all :count chosen.', ['count' => $kept])
            : __('Saved. Every card printed from now on is arranged this way.'));
    }

    // ------------------------------------------------------------------

    /** @return array{0: string, 1: Form, 2: string, 3: array<string, array{label: string, form: Form, class: bool}>} */
    private function asked(Request $request): array
    {
        $scopes = CardLayout::scopes();
        $scope = (string) $request->input('scope');
        abort_unless(isset($scopes[$scope]), 404);
        $form = $scopes[$scope]['form'];
        $card = (string) $request->input('card');
        abort_unless(in_array($card, CardLayout::cardsFor($form), true), 404);

        return [$scope, $form, $card, $scopes];
    }

    private function layoutOf(string $card, string $scope, Form $form): array
    {
        // A level shows its own, not that of the class that stands for it here.
        return $scope === CardLayout::ofClass($form) ? CardLayout::of($form, $card)
            : CardLayout::clean($card, is_array($kept = setting(CardLayout::setting($card, $scope))) ? $kept : CardLayout::original($card));
    }

    /** The words and the letterhead of the level the card is of, in a school that runs both. */
    private function workIn(Form $form): Form
    {
        LevelContext::followRecord($form->school_level);
        HouseWords::tune();

        return $form;
    }
}
