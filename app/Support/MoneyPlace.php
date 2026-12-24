<?php

namespace App\Support;

use App\Models\ChartOfAccount;
use App\Models\PaymentAccount;
use App\Models\PaymentAccountType;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Whether money went where its method says (round 4, M18).
 *
 * Cash recorded as "Paid into: Bank" was not questioned, so the till was
 * short and the bank over by the same amount, and a bank account could be
 * linked to the cash account of the ledger. A method and an account that do
 * not go together are asked about, not refused: the bursar may really have
 * taken the cash to the bank. The link to the wrong ledger account is
 * refused, because nothing makes it right.
 */
class MoneyPlace
{
    private const METHODS = [
        'cash' => 'cash',
        'bank' => 'bank', 'bank_transfer' => 'bank', 'cheque' => 'bank',
        'mtn_momo' => 'mobile', 'orange_money' => 'mobile', 'MTN Mobile Money' => 'mobile', 'Orange Money' => 'mobile',
        'Cash' => 'cash', 'Bank' => 'bank', 'Cheque' => 'bank',
    ];

    private const WORDS = [
        'cash' => ['cash', 'caisse', 'till', 'especes'],
        'mobile' => ['mobile', 'momo', 'orange', 'mtn'],
        'bank' => ['bank', 'banque'],
    ];

    /** "cash", "bank", "mobile", or null when it cannot be told. */
    public static function ofMethod(?string $method): ?string
    {
        return self::METHODS[$method ?? ''] ?? null;
    }

    public static function ofAccount(?PaymentAccount $account): ?string
    {
        return $account ? self::ofType($account->accountType) : null;
    }

    public static function ofType(?PaymentAccountType $type): ?string
    {
        $words = Str::lower(Str::ascii($type?->slug.' '.$type?->title));
        foreach (self::WORDS as $kind => $known) {
            if (Str::contains($words, $known)) {
                return $kind;
            }
        }

        return null;
    }

    /**
     * What to ask about this method and this account, or null when they go
     * together. Nothing is asked of a school that has no better place for the
     * money, nor about mobile money swept into the bank.
     */
    public static function doubt(?string $method, PaymentAccount|int|string|null $account): ?string
    {
        $account = $account instanceof PaymentAccount || ! $account ? $account : PaymentAccount::with('accountType')->find($account);
        $paid = self::ofMethod($method);
        $place = self::ofAccount($account ?: null);
        if (! $paid || ! $place || ($paid === 'cash') === ($place === 'cash')) {
            return null;
        }
        $better = PaymentAccount::active()->with('accountType')->get()->contains(fn ($a) => (self::ofAccount($a) === 'cash') === ($paid === 'cash') && self::ofAccount($a) !== null);

        return $better ? self::words($paid === 'cash', $account->title) : null;
    }

    /** @throws ValidationException when it is doubtful and nobody has said that it is right */
    public static function check(?string $method, PaymentAccount|int|string|null $account, bool $checked): void
    {
        if (! $checked && ($why = self::doubt($method, $account))) {
            throw ValidationException::withMessages(['place_checked' => $why]);
        }
    }

    /** Why an account of this type cannot be this ledger account, or null when it can. */
    public static function wrongLedger(?PaymentAccountType $type, ?ChartOfAccount $ledger): ?string
    {
        $kind = self::ofType($type);
        if (! $ledger || ! $kind) {
            return null;
        }
        $isCash = str_starts_with((string) $ledger->account_code, '57');
        $isBank = str_starts_with((string) $ledger->account_code, '52');
        $names = ['type' => $type->title, 'ledger' => $ledger->account_code.' '.$ledger->account_name];

        return match (true) {
            $kind === 'cash' && $isBank => __('This is a :type, and :ledger is a bank account in the ledger. Choose a cash account (57).', $names),
            $kind !== 'cash' && $isCash => __('This is a :type, and :ledger is the cash account of the ledger. Choose its own account (52 for a bank).', $names),
            default => null,
        };
    }

    /**
     * What a page needs to ask while the form is being filled in
     * (partials/money-place).
     *
     * @return array<string, mixed>
     */
    public static function forPage(): array
    {
        $accounts = PaymentAccount::active()->with('accountType')->get()->mapWithKeys(fn ($a) => [$a->id => ['kind' => self::ofAccount($a), 'title' => $a->title]])->filter(fn ($a) => $a['kind']);

        return [
            'methods' => self::METHODS,
            'accounts' => (object) $accounts->all(),
            'cash' => self::words(true, ':account'),
            'other' => self::words(false, ':account'),
        ];
    }

    private static function words(bool $cash, string $title): string
    {
        return $cash
            ? __('This is cash, and :account is not a cash box. Choose the cash box, or say that it is right.', ['account' => $title])
            : __('This is not cash, and :account is a cash box. Choose the bank or mobile-money account, or say that it is right.', ['account' => $title]);
    }
}
