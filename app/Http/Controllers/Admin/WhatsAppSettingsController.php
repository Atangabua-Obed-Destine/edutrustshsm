<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Concerns\AuthorizesModule;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppConsent;
use App\Models\WhatsAppMessage;
use App\Services\EdutrustPay\SchedulerPulse;
use App\Services\WhatsApp\Meta;
use App\Services\WhatsApp\Texts;
use App\Support\WhatsAppNumber;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Validation\Rule;

/**
 * What the school's WhatsApp number is used for, and its connection to Meta.
 */
class WhatsAppSettingsController extends Controller implements HasMiddleware
{
    use AuthorizesModule;

    protected static string $access = 'whatsapp';

    protected static function extraMiddleware(): array
    {
        return [static::can('whatsapp.setting', ['show', 'save', 'connect', 'check', 'register', 'askApproval', 'test', 'disconnect'])];
    }

    public function show()
    {
        $callback = route('whatsapp.webhook');
        $host = (string) parse_url($callback, PHP_URL_HOST);

        return view('admin.whatsapp.settings', [
            'account' => WhatsAppAccount::current(),
            'pulse' => SchedulerPulse::state(),
            'callback' => $callback,
            // Meta calls from outside, and only over https.
            'reachable' => str_starts_with($callback, 'https://') && $host !== 'localhost' && ! str_ends_with($host, '.test') && ! str_ends_with($host, '.local') && ! filter_var($host, FILTER_VALIDATE_IP),
        ]);
    }

    /** What is sent, when, and to whom. */
    public function save(Request $request)
    {
        $rules = [
            'enabled' => ['nullable', 'boolean'], 'ask' => ['nullable', 'boolean'], 'sunday' => ['nullable', 'boolean'],
            'days_before_1' => ['required', 'integer', 'min:0', 'max:60'], 'days_before_2' => ['nullable', 'integer', 'min:0', 'max:60'],
            'late_every' => ['required', 'integer', 'min:3', 'max:90'], 'late_times' => ['required', 'integer', 'min:1', 'max:12'],
            'deadline_1' => ['required', 'integer', 'min:0', 'max:30'], 'deadline_2' => ['nullable', 'integer', 'min:0', 'max:30'],
            'from' => ['required', 'date_format:H:i'], 'until' => ['required', 'date_format:H:i', 'after:from'],
        ];
        foreach (Texts::kinds() as $kind) {
            $rules["modes.{$kind}"] = ['nullable', Rule::in(Texts::modes($kind))];
        }
        $in = $request->validate($rules, ['until.after' => __('The last hour must come after the first.')]);

        $account = WhatsAppAccount::current();
        $wanted = (bool) ($in['enabled'] ?? false);
        $on = $wanted && ($account->connected() || WhatsAppAccount::practice());
        $days = fn ($a, $b) => collect([$a, $b])->filter(fn ($d) => $d !== null && $d !== '')->map(fn ($d) => (int) $d)->unique()->sortDesc()->values()->all();

        $account->fill([
            'enabled' => $on,
            'modes' => collect(Texts::kinds())->mapWithKeys(fn ($k) => [$k => $in['modes'][$k] ?? WhatsAppAccount::OFF])->all(),
            'settings' => [
                'ask' => (bool) ($in['ask'] ?? false),
                'sunday' => (bool) ($in['sunday'] ?? false),
                'days_before' => $days($in['days_before_1'], $in['days_before_2'] ?? null),
                'late_every' => (int) $in['late_every'],
                'late_times' => (int) $in['late_times'],
                'deadline_days' => $days($in['deadline_1'], $in['deadline_2'] ?? null),
                'from' => $in['from'],
                'until' => $in['until'],
            ],
            'updated_by' => $request->user()->id,
        ])->save();
        $this->log($account, 'updated');

        $back = redirect()->route('admin.whatsapp-settings.show');

        return $wanted && ! $on
            ? $back->with('error', __('Saved, but not switched on: connect the school\'s number first.'))
            : $back->with('success', __('Saved.'));
    }

    /** The numbers and keys from Meta. */
    public function connect(Request $request)
    {
        $account = WhatsAppAccount::current();
        $in = $request->validate([
            'phone_number_id' => ['required', 'regex:/^\d{5,40}$/'],
            'waba_id' => ['required', 'regex:/^\d{5,40}$/'],
            'access_token' => [$account->token() ? 'nullable' : 'required', 'string', 'min:40', 'max:1000', 'regex:/^\S+$/'],
            'app_secret' => [$account->appSecret() ? 'nullable' : 'required', 'regex:/^[a-f0-9]{32}$/i'],
        ], [
            'phone_number_id.regex' => __('The phone number ID has only digits. It is not the phone number itself.'),
            'waba_id.regex' => __('The account ID has only digits.'),
            'access_token.min' => __('That is too short for an access token.'),
            'access_token.regex' => __('The token has no spaces or new lines in it.'),
            'app_secret.regex' => __('The app secret is 32 letters and digits.'),
        ]);

        // Another account starts afresh: the old one's approvals mean nothing for it.
        if ($account->waba_id && $account->waba_id !== $in['waba_id']) {
            $account->fill(['templates' => [], 'limit_tier' => null]);
        }
        $account->fill(['phone_number_id' => $in['phone_number_id'], 'waba_id' => $in['waba_id'], 'updated_by' => $request->user()->id]);
        foreach (['access_token', 'app_secret'] as $key) {
            if (filled($in[$key] ?? null)) {
                $account->{$key} = trim($in[$key]);
            }
        }
        $account->save();
        $this->log($account, 'connected');

        return $this->check();
    }

    public function check()
    {
        $r = (new Meta(WhatsAppAccount::current()))->check();

        return $this->toConnection($r['ok'], $r['words']);
    }

    public function register(Request $request)
    {
        $pin = $request->validate(['pin' => ['required', 'digits:6']], ['pin.digits' => __('Exactly six digits.')])['pin'];
        $r = (new Meta(WhatsAppAccount::current()))->register($pin);
        if (! $r['ok']) {
            return $this->toConnection(false, $r['words']);
        }
        $this->log(WhatsAppAccount::current(), 'registered');
        $checked = (new Meta(WhatsAppAccount::current()))->check();

        return $this->toConnection($checked['ok'], __('The number is registered. Keep the six digits with the school\'s papers.').' '.$checked['words']);
    }

    public function askApproval()
    {
        $r = (new Meta(WhatsAppAccount::current()))->askApproval();
        $back = redirect()->to(route('admin.whatsapp-settings.show').'#texts');
        if ($r['sent']) {
            $back->with('success', trans_choice('{1} 1 text was handed to Meta.|[2,*] :count texts were handed to Meta.', $r['sent'], ['count' => $r['sent']]).' '.__('It usually answers within a day.'));
        }
        if ($r['problems']) {
            $back->with('error', implode(' ', $r['problems']));
        }

        return $r['sent'] || $r['problems'] ? $back : $back->with('success', __('Meta already has every text. Their state is up to date.'));
    }

    /** One approved text, with made-up values, to a number the person types: their own. */
    public function test(Request $request)
    {
        $number = WhatsAppNumber::one($request->validate(['number' => ['required', 'string', 'max:30']])['number']);
        $account = WhatsAppAccount::current();
        $kind = collect(Texts::kinds())->first(fn ($k) => $account->languageFor($k, app()->getLocale()));
        $why = match (true) {
            WhatsAppAccount::practice() => __('This is a practice system: it never talks to WhatsApp.'),
            ! $number => __('That is not a mobile number.'),
            $account->trouble() !== null => $account->trouble(),
            ! $kind => __('Meta has not approved a text yet, so there is nothing to test with.'),
            default => null,
        };
        if ($why !== null) {
            return $this->toConnection(false, $why);
        }
        $language = $account->languageFor($kind, app()->getLocale());
        $answer = (new Meta($account))->sendTemplate($number, $kind, $language, Texts::example($kind));
        WhatsAppMessage::create([
            'direction' => 'out', 'kind' => 'test', 'person_type' => WhatsAppConsent::STAFF, 'person_id' => $request->user()->id, 'number' => $number,
            'language' => $language, 'body' => Texts::fill($kind, $language, Texts::example($kind)), 'template' => Texts::name($kind), 'created_by' => $request->user()->id,
        ] + WhatsAppOfficeController::became($answer));

        return $this->toConnection($answer['ok'], $answer['ok'] ? __('Sent. Look at the phone: it is an example with a made-up name.') : $answer['words']);
    }

    /** Forget the keys. What was sent stays on record. */
    public function disconnect(Request $request)
    {
        $account = WhatsAppAccount::current();
        $account->forceFill([
            'enabled' => false, 'phone_number_id' => null, 'waba_id' => null, 'access_token' => null, 'app_secret' => null, 'home' => null,
            'display_number' => null, 'verified_name' => null, 'quality' => null, 'limit_tier' => null, 'templates' => [],
            'problem_code' => null, 'problem' => null, 'checked_at' => null, 'webhook_verified_at' => null, 'updated_by' => $request->user()->id,
        ])->save();
        $this->log($account, 'disconnected');

        return redirect()->route('admin.whatsapp-settings.show')->with('success', __('Disconnected. No message goes any more.'));
    }

    private function toConnection(bool $ok, string $words)
    {
        return redirect()->to(route('admin.whatsapp-settings.show').'#connection')->with($ok ? 'success' : 'error', $words);
    }

    /** In the audit trail, without the keys. */
    private function log(WhatsAppAccount $account, string $what): void
    {
        AuditLog::log($what, 'whatsapp', $account->id, null, [
            'enabled' => $account->enabled, 'modes' => $account->modes, 'settings' => $account->settings, 'phone_number_id' => $account->phone_number_id,
        ]);
    }
}
