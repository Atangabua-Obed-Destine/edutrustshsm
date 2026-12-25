<?php

namespace App\Support;

use App\Models\ChartOfAccount;
use App\Models\PaymentAccount;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * What money put into, or taken out of, a cash box or bank by hand is for,
 * and the ledger account that goes with each answer. Fees, other income,
 * expenses, salaries and transfers have screens of their own; this is for
 * what is none of those.
 *
 * The account is the usual SYSCOHADA one; the accountant may choose another
 * on the form.
 */
class MoneyReason
{
    /**
     * The one answer that posts nothing: the ledger has the money and this
     * book does not, and no record of its own could put it there (an entry
     * made by hand on the ledger account, for one). Without it, such a gap on
     * Ledger Health could never be closed from the side of the book.
     *
     * Money that has its own receipt, expense or salary is never typed again:
     * it is linked to the book from the Unlinked list, or the daybook would
     * have it twice. The answer is refused while such a record waits there.
     */
    public const BOOK_ONLY = 'book_only';

    /** reason => [what the person reads, ledger account code]. */
    public const IN = [
        'owner' => ['Money put in by the owner', '104'],
        'bank_loan' => ['A loan from a bank', '162'],
        'other_loan' => ['A loan from someone else', '168'],
        'surplus' => ['More money counted than the book says', '758'],
        self::BOOK_ONLY => ['Already in the ledger: correct this book only', null],
        'other' => ['Something else', null],
    ];

    public const OUT = [
        'bank_charges' => ['Bank charges', '631'],
        'owner' => ['Money taken by the owner', '104'],
        'bank_loan' => ['Repaying a bank loan', '162'],
        'other_loan' => ['Repaying another loan', '168'],
        'shortage' => ['Less money counted than the book says', '658'],
        self::BOOK_ONLY => ['Already in the ledger: correct this book only', null],
        'other' => ['Something else', null],
    ];

    /**
     * The answers for this cash box or bank: one that is not in the ledger has
     * no ledger to be brought in line with.
     *
     * @return array<string, array{0: string, 1: ?string}>
     */
    public static function of(bool $in, ?PaymentAccount $box = null): array
    {
        $all = $in ? self::IN : self::OUT;

        return $box && ! $box->chart_of_account_id ? array_diff_key($all, [self::BOOK_ONLY => 1]) : $all;
    }

    /** These have to say more than their name does. */
    public static function needsExplaining(?string $reason): bool
    {
        return in_array($reason, ['other', self::BOOK_ONLY], true);
    }

    public static function label(?string $reason, bool $in): ?string
    {
        $known = self::of($in)[$reason] ?? null;

        return $known ? __($known[0]) : null;
    }

    /**
     * Accounts the other side of the entry may be. Not another cash box or
     * bank (that is a transfer), nor what pupils owe (that is Collect Fees).
     *
     * @return Collection<int, ChartOfAccount>
     */
    public static function accounts(): Collection
    {
        return ChartOfAccount::postable()->where('class_number', '!=', 5)->where('account_code', 'not like', '41%')->orderBy('account_code')->get();
    }

    /**
     * The usual account of each reason, as far as this school's chart has it.
     *
     * @return array<string, int> reason => account id
     */
    public static function usual(bool $in, ?Collection $accounts = null): array
    {
        $byCode = ($accounts ?? self::accounts())->keyBy('account_code');

        return collect(self::of($in))->map(fn (array $r) => $r[1] ? $byCode->get($r[1])?->id : null)->filter()->all();
    }

    /**
     * The account the other side of the entry goes to, or null when this cash
     * box is not in the ledger at all, or the ledger already has the money
     * (nothing of it is posted).
     *
     * @throws ValidationException when the box is in the ledger and no account can be told
     */
    public static function accountFor(PaymentAccount $box, bool $in, string $reason, ?int $chosen): ?int
    {
        if (! $box->chart_of_account_id || $reason === self::BOOK_ONLY) {
            return null;
        }

        $accounts = self::accounts();
        $id = $chosen ?: (self::usual($in, $accounts)[$reason] ?? null);
        if (! $id) {
            throw ValidationException::withMessages(['ledger_account_id' => self::of($in)[$reason][1]
                ? __('The chart of accounts has no account :code for this. Choose the account it goes to.', ['code' => self::of($in)[$reason][1]])
                : __('Choose the account of the ledger this goes to.')]);
        }
        if (! $accounts->contains('id', $id)) {
            $account = ChartOfAccount::find($id);
            throw ValidationException::withMessages(['ledger_account_id' => match (true) {
                (int) $account?->class_number === 5 => __('Money moved between two cash boxes or banks is a transfer: record it under Fund Transfers.'),
                str_starts_with((string) $account?->account_code, '41') => __('Money from pupils is received at Collect Fees, so that the receipt and the bill follow.'),
                default => __('This account cannot be posted to. Choose another.'),
            }]);
        }

        return (int) $id;
    }
}
