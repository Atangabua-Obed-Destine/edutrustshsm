<?php

namespace App\Services\WhatsApp;

use App\Models\WhatsAppAccount;
use Illuminate\Support\Str;

/**
 * The automatic messages, word for word, in English and in French.
 *
 * Meta only lets a school write first with a text it has approved beforehand,
 * so these are fixed: {{1}}, {{2}}... are the only parts that change. To change
 * the words, change the number at the end of the name too: Meta approves a name
 * once, and the old one stays in use until then.
 *
 * Never a mark, never a decision, never a password: a phone is shared more
 * often than a parent's page is. And neither "pupil" nor "student": one text
 * serves the primary school and the secondary, so a child goes by name.
 */
class Texts
{
    public const LANGUAGES = ['en', 'fr'];

    private const FOOTERS = [
        'en' => 'Reply STOP to end these messages.',
        'fr' => 'Répondez ARRET pour ne plus en recevoir.',
    ];

    private const ALL = [
        'fee_due' => [
            'name' => 'family_fee_due_1',
            'list' => true,
            'en' => 'Hello {{1}}, this is a reminder from {{2}} about school fees. To pay for {{3}}: {{4}} in all, by {{5}}. If you have already paid, please send your receipt from the parent page or bring it to the school.',
            'fr' => 'Bonjour {{1}}, ceci est un rappel de {{2}} au sujet des frais de scolarité. À payer pour {{3}} : {{4}} au total, avant le {{5}}. Si vous avez déjà payé, envoyez votre reçu depuis la page des parents ou apportez-le à l\'école.',
            'example' => ['Mary Tabe', 'Our School', 'John Tabe (Tuition)', '50 000 FCFA', '15/01/2027'],
        ],
        'fee_late' => [
            'name' => 'family_fee_late_1',
            'list' => true,
            'en' => 'Hello {{1}}, this is a message from {{2}} about school fees. For {{3}}, {{4}} was due by {{5}} and has not reached us yet. If you have already paid, please send your receipt from the parent page or bring it to the school. If there is a difficulty, please come and talk to us.',
            'fr' => 'Bonjour {{1}}, ceci est un message de {{2}} au sujet des frais de scolarité. Pour {{3}}, {{4}} étaient à payer avant le {{5}} et ne nous sont pas encore parvenus. Si vous avez déjà payé, envoyez votre reçu depuis la page des parents ou apportez-le à l\'école. En cas de difficulté, venez nous en parler.',
            'example' => ['Mary Tabe', 'Our School', 'John Tabe (Tuition)', '50 000 FCFA', '15/01/2027'],
        ],
        'paid' => [
            'name' => 'family_payment_received_1',
            'list' => false,
            'en' => 'Hello {{1}}, {{2}} has received {{3}}, paid on {{4}} for {{5}}. Receipt number: {{6}}. Left to pay: {{7}}. Thank you.',
            'fr' => 'Bonjour {{1}}, {{2}} a bien reçu {{3}}, payés le {{4}} pour {{5}}. Numéro du reçu : {{6}}. Reste à payer : {{7}}. Merci.',
            'example' => ['Mary Tabe', 'Our School', '25 000 FCFA', '10/01/2027', 'John Tabe (Tuition)', 'RCP-000118', '25 000 FCFA'],
        ],
        'refused' => [
            'name' => 'family_receipt_refused_1',
            'list' => false,
            'en' => 'Hello {{1}}, {{2}} could not accept the payment receipt of {{3}} you sent on {{4}} for {{5}}. Reason given: {{6}}. Please send the right receipt from the parent page or come to the school.',
            'fr' => 'Bonjour {{1}}, {{2}} n\'a pas pu accepter le reçu de paiement de {{3}} que vous avez envoyé le {{4}} pour {{5}}. Raison donnée : {{6}}. Veuillez envoyer le bon reçu depuis la page des parents ou passer à l\'école.',
            'example' => ['Mary Tabe', 'Our School', '25 000 FCFA', '10/01/2027', 'John Tabe', 'the picture cannot be read'],
        ],
        'results' => [
            'name' => 'family_report_card_ready_1',
            'list' => true,
            'en' => 'Hello {{1}}, the {{2}} report card of {{3}} is ready at {{4}}. Sign in to the parent page to read it: {{5}}. We never ask for your password on WhatsApp.',
            'fr' => 'Bonjour {{1}}, le bulletin ({{2}}) de {{3}} est prêt à {{4}}. Connectez-vous à la page des parents pour le lire : {{5}}. Nous ne demandons jamais votre mot de passe sur WhatsApp.',
            'example' => ['Mary Tabe', 'First Term', 'John Tabe', 'Our School', 'school.example.org/parent'],
        ],
        'application' => [
            'name' => 'family_application_news_1',
            'list' => false,
            'en' => 'Hello {{1}}, there is news about application {{2}} for {{3}} to {{4}}. Sign in to your application page to read it: {{5}}. For any question, please contact the school.',
            'fr' => 'Bonjour {{1}}, il y a du nouveau pour la demande {{2}} de {{3}} à {{4}}. Connectez-vous à votre page de candidature pour le lire : {{5}}. Pour toute question, veuillez contacter l\'école.',
            'example' => ['Mary Tabe', 'APP-2027-0042', 'John Tabe', 'Our School', 'school.example.org/apply'],
        ],
        'deadline' => [
            'name' => 'staff_marks_deadline_1',
            'list' => true,
            'en' => 'Hello {{1}}, this is a reminder from {{2}}. {{3}} marks close at the end of {{4}} and you still have {{5}} to send in. A draft does not count: please press Submit before then.',
            'fr' => 'Bonjour {{1}}, ceci est un rappel de {{2}}. Les notes ({{3}}) seront closes à la fin du {{4}} et il vous reste {{5}} à envoyer. Un brouillon ne compte pas : veuillez appuyer sur Soumettre avant cette date.',
            'example' => ['Peter Fon', 'Our School', 'First Sequence', '20/01/2027', '2 sheets (Form 1 A Mathematics, Form 2 B Mathematics)'],
        ],
    ];

    /** The kinds a school chooses one by one. @return list<string> */
    public static function kinds(): array
    {
        return array_keys(self::ALL);
    }

    public static function exists(string $kind): bool
    {
        return isset(self::ALL[$kind]);
    }

    public static function name(string $kind): string
    {
        return self::ALL[$kind]['name'];
    }

    public static function text(string $kind, string $language): string
    {
        return self::ALL[$kind][$language];
    }

    public static function footer(string $language): string
    {
        return self::FOOTERS[$language] ?? self::FOOTERS['en'];
    }

    public static function example(string $kind): array
    {
        return self::ALL[$kind]['example'];
    }

    /** Goes to many people at once, so it can be a list an office checks. */
    public static function isList(string $kind): bool
    {
        return self::ALL[$kind]['list'];
    }

    /** @return list<string> */
    public static function modes(string $kind): array
    {
        return self::isList($kind)
            ? [WhatsAppAccount::OFF, WhatsAppAccount::CHECK, WhatsAppAccount::AUTO]
            : [WhatsAppAccount::OFF, WhatsAppAccount::AUTO];
    }

    /** What a kind of message is called, those sent by hand and those that came in too. */
    public static function label(string $kind): string
    {
        return match ($kind) {
            'fee_due' => __('Fees to pay soon'),
            'fee_late' => __('Late fees'),
            'paid' => __('A payment was received'),
            'refused' => __('A payment receipt was refused'),
            'results' => __('Report cards are ready'),
            'application' => __('News about an application'),
            'deadline' => __('Marks are due soon'),
            'receipt' => __('Receipt'),
            'reminder' => __('Fee reminder'),
            'answer' => __('Answer to a receipt'),
            'invite' => __('Invitation to the parent page'),
            'text' => __('Message'),
            'test' => __('Test message'),
            'reply' => __('Reply'),
            'stop' => __('Asked to stop'),
            default => $kind,
        };
    }

    /** Who gets it, for the settings screen. */
    public static function who(string $kind): string
    {
        return match ($kind) {
            'fee_due', 'fee_late' => __('One message a family, with all its children in the school.'),
            'paid' => __('The parent, for each payment, a few minutes after it is recorded.'),
            'refused' => __('The parent who sent the receipt.'),
            'results' => __('The parent, when report cards are published. Never the marks, and not where a card is kept back.'),
            'application' => __('Whoever applied, when the school accepts or refuses. The message does not say which.'),
            'deadline' => __('Teachers with mark sheets still to send in.'),
            default => '',
        };
    }

    /** The message as it will be read. */
    public static function fill(string $kind, string $language, array $values): string
    {
        $places = [];
        foreach (array_values($values) as $i => $value) {
            $places['{{'.($i + 1).'}}'] = $value;
        }

        // All at once: a name that itself holds {{2}} stays as it is.
        return strtr(self::text($kind, $language), $places)."\n\n".self::footer($language);
    }

    /** One value of a message: one line, never empty, not endless. The space inside an amount stays, so it is not cut in two. */
    public static function clean(mixed $value): string
    {
        $value = trim((string) preg_replace('/[^\S\x{A0}]+/u', ' ', (string) $value));

        return $value === '' ? '-' : Str::limit($value, 180, '…');
    }

    /** What is sent to Meta for approval. */
    public static function forApproval(string $kind, string $language): array
    {
        return [
            'name' => self::name($kind),
            'language' => $language,
            'category' => 'UTILITY',
            'parameter_format' => 'positional',
            'components' => [
                ['type' => 'BODY', 'text' => self::text($kind, $language), 'example' => ['body_text' => [self::example($kind)]]],
                ['type' => 'FOOTER', 'text' => self::footer($language)],
            ],
        ];
    }
}
