<?php

namespace App\Http\Controllers;

use App\Models\IssuedDocument;
use App\Models\ResultHold;
use App\Models\SchoolSetting;
use App\Models\TermResult;
use App\Support\CheckCode;
use Illuminate\Http\Request;

/**
 * The public page a certificate's check code opens: whether the school issued
 * that paper, and what it said when it did. A forged or altered copy shows up
 * against the register.
 */
class DocumentVerificationController extends Controller
{
    public function show(Request $request, ?string $code = null)
    {
        if ($code === null && $request->filled('code')) {
            $typed = CheckCode::normalise($request->query('code'));

            return redirect()->route('document.verify', $typed !== '' ? $typed : null);
        }

        $settings = SchoolSetting::current();

        if ($code === null) {
            return response()->view('verify-document', ['settings' => $settings, 'document' => null, 'asked' => false]);
        }

        $normalised = CheckCode::normalise($code);
        $document = strlen($normalised) === 12
            ? IssuedDocument::withoutBranchScope()->where('verify_code', $normalised)->first()
            : null;

        return response()->view('verify-document', [
            'settings' => $settings,
            'document' => $document,
            'asked' => true,
            'code' => $normalised,
            'results' => $document?->type === IssuedDocument::REPORT_CARD ? $this->results($document) : null,
        ], $document ? 200 : 404);
    }

    /**
     * What a report card's results are in the school's books now, to set
     * beside the paper: none while the results are not published, or are
     * withheld, so the page tells no more than the school has told.
     *
     * @return array{shown: bool, rows: array<string, string>}
     */
    private function results(IssuedDocument $document): array
    {
        $result = TermResult::withoutBranchScope()->with('enrollment')->find($document->term_result_id);
        if (! $result || ! ($result->is_published || $result->isRecorded()) || ResultHold::holds($result)) {
            return ['shown' => false, 'rows' => []];
        }
        $rows = [];
        if ($result->term_average !== null) {
            $rows[__('Term Average')] = SchoolSetting::writeMark((float) $result->term_average).' / '.$result->outOf();
            if ($result->class_rank) {
                $rows[__('Class Rank')] = $result->class_rank.' / '.$result->total_students;
            }
            $rows[__('Decision')] = (float) $result->term_average >= $result->passMark() ? __('Pass') : __('Below the pass mark');
        }

        return ['shown' => true, 'rows' => $rows];
    }
}
