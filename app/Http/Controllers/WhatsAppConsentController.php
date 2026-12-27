<?php

namespace App\Http\Controllers;

use App\Models\Applicant;
use App\Models\Guardian;
use App\Models\User;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppConsent;
use App\Support\WhatsAppNumber;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * A person's own answer to "may the school write to you on WhatsApp?", from
 * their own page: parent, applicant or staff. Always theirs to change, and so
 * are the number and the language.
 */
class WhatsAppConsentController extends Controller
{
    public function parent(Request $request)
    {
        return $this->answer($request, Auth::guard('guardians')->user());
    }

    public function applicant(Request $request)
    {
        return $this->answer($request, Auth::guard('applicant')->user());
    }

    public function staff(Request $request)
    {
        return $this->answer($request, Auth::guard('web')->user());
    }

    private function answer(Request $request, Guardian|Applicant|User $person)
    {
        // The question was never put, and nobody answered before: nothing to change.
        abort_unless(WhatsAppAccount::asks() || WhatsAppConsent::of($person), 404);
        $in = $request->validate(['wa_answer' => ['required', 'in:yes,no'], 'wa_number' => ['nullable', 'string', 'max:30'], 'wa_language' => ['nullable', 'in:en,fr']]);
        $yes = $in['wa_answer'] === 'yes';

        // One's own number may be typed: the person themselves is at the page.
        $number = WhatsAppNumber::one($in['wa_number'] ?? null);
        if ($yes && ! $number) {
            return redirect()->to(url()->previous().'#whatsapp')->withInput()
                ->withErrors(['wa_number' => __('That is not a mobile number. Write it as you give it to friends, for example 677 12 34 56.')]);
        }
        WhatsAppConsent::answer($person, $yes, 'portal', $yes ? $number : null, $in['wa_language'] ?? null);

        return back()->with('success', $yes ? __('Thank you. We will write to you on WhatsApp.') : __('We will not write to you on WhatsApp.'));
    }
}
