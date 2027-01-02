<?php
require_once __DIR__ . '/DialogueView.php';
require_once __DIR__ . '/MissingFieldQuestionService.php';
require_once __DIR__ . '/OptionalBudgetPromptService.php';
require_once __DIR__ . '/SourceHandlingService.php';

/**
 * Canonical progression boundary after trip-need state has been mutated.
 *
 * The ordering of missing fields remains owned by MaxSearchApi for now; this
 * service owns the single decision between completing into the check screen
 * and asking the next deterministic missing-field question.
 */
class NeedProgressionService
{
    public static function advance($chatId, array $questionOptions = []): array
    {
        $missing = class_exists('MaxSearchApi')
            ? MaxSearchApi::getAiMissingFields($chatId)
            : [];

        if (isset($questionOptions['sol_input'])
            && !ConversationRecorder::solTurnCurrent($chatId,$questionOptions['sol_input'])) {
            return ['complete'=>false,'missing'=>$missing,'next_field'=>null,'deferred_to_newer_input'=>true];
        }

        if (SourceHandlingService::askHotelIntentIfPending($chatId,$questionOptions)) {
            return ['complete'=>false,'missing'=>$missing,'next_field'=>'hotel_intent'];
        }

        if (empty($missing)) {
            $qualification=SourceHandlingService::completeQualification($chatId,$questionOptions);
            if($qualification!==null){
                if(!$qualification)DialogueView::sourceQualificationStart($chatId,[],false);
                return ['complete'=>true,'missing'=>[],'next_field'=>null];
            }
            // The optional budget clarification belongs to the first completed
            // check of the current start-session only. Reusing the existing
            // statusCheck row avoids a second prompt after later corrections
            // without introducing another piece of dialogue/product state.
            $hadCompletedCheck = class_exists('MaxSearchApi')
                && method_exists('MaxSearchApi', 'getLastValue')
                && MaxSearchApi::getLastValue($chatId, MaxSearchApi::$statusCheck) !== false;
            $sol = is_callable([AiInvocationService::class,'solDialogueEligible'])
                && AiInvocationService::solDialogueEligible($chatId);
            $budget = null;
            if ($sol && !$hadCompletedCheck) {
                $current = MaxSearchApi::getAiSearchContext($chatId);
                if (empty($current['budget']) && empty($current['preferences']) && empty($current['negative_preferences'])) {
                    require_once __DIR__.'/SolDialogueText.php';
                    $proposal = SolDialogueText::followUp($chatId,'budget',$questionOptions);
                    if ($proposal === null) {
                        return ['complete'=>false,'missing'=>[],'next_field'=>null,'deferred_to_newer_input'=>true];
                    }
                    $budget = SolDialogueText::question('budget',$proposal);
                }
            }
            // One technical summary. A declined or unanswered budget never
            // triggers a second message, blocks the search or changes the trip.
            if ($sol) {
                DialogueView::check($chatId,$budget);
            } else {
                $checkSent = DialogueView::check($chatId);
                if ($hadCompletedCheck) $checkSent = false;
                if ($checkSent) OptionalBudgetPromptService::sendIfMissing($chatId);
            }
            return [
                'complete' => true,
                'missing' => [],
                'next_field' => null,
            ];
        }

        // Native input is recorded before its own collector runs. If another
        // recorded customer message already answers this exact child question,
        // leave the prompt to that newer turn rather than sending stale text.
        if (($missing[0] ?? '') === 'children'
            && SourceHandlingService::newerQueuedChildAnswer($chatId)) {
            return [
                'complete' => false,
                'missing' => $missing,
                'next_field' => 'children',
                'deferred_to_newer_input' => true,
            ];
        }

        MissingFieldQuestionService::sendForMissing($chatId, $missing, $questionOptions);
        return [
            'complete' => false,
            'missing' => $missing,
            'next_field' => (string)$missing[0],
        ];
    }
}
