<?php

require_once __DIR__.'/../services/RuntimeStorage.php';
require_once __DIR__.'/../services/ConversationStateRepository.php';
require_once __DIR__.'/../services/NeedApplicationService.php';
require_once __DIR__.'/../services/NeedProgressionService.php';
require_once __DIR__.'/../services/IntegrationRegistry.php';
require_once __DIR__.'/../services/OptionalBudgetPromptService.php';
require_once __DIR__.'/AiMessageHandler.php';

/** Capture explicit budget only inside the controller's existing self-service AI branch. */
final class AiBudgetHandler
{
    public static function handle($chatId, string $text): bool
    {
        if (!RuntimeStorage::usesMysql()) return false;
        try {
            $resolved=NeedApplicationService::resolveAndApply($chatId,'budget',$text);
        } catch (Throwable $e) {
            $resolved=NeedValueResolver::resolve('budget',$text);
            $resolved['applied']=false; // No DB details or false success acknowledgement.
        }
        if (!$resolved['recognized']) return false;
        if (empty($resolved['applied'])) {
            IntegrationRegistry::messenger()->send($chatId,'Не удалось сохранить бюджет. Его можно повторить или сообщить менеджеру.');
            return (bool)$resolved['only_budget'];
        }
        if (!$resolved['only_budget']) {
            $period=self::accompanyingPeriod($resolved);
            if ($period === null) return false;
            // Keep the entire date choice with the date owner. The amount
            // cannot be interpreted as a day, age or trip duration.
            return AiMessageHandler::handleDepartureChoice($chatId,$period,'','date');
        }
        NeedProgressionService::advance($chatId);
        return true;
    }

    private static function accompanyingPeriod(array $resolved): ?string
    {
        $rest=$resolved['remaining_text'] ?? '';
        if ($rest === '') return null;
        return (DateParser::numericPeriod($rest) ?? DateParser::departurePair($rest)) !== null ? $rest : null;
    }

    /** Other mixed edits still go to check guidance without a partial money write. */
    public static function handleCheck($chatId, string $text): bool
    {
        if (!RuntimeStorage::usesMysql()) return false;
        $resolved=NeedValueResolver::resolve('budget',$text);
        $period=null;
        if (!empty($resolved['recognized']) && empty($resolved['only_budget'])) {
            $period=self::accompanyingPeriod($resolved);
            if ($period === null || MaxSearchApi::getEditMode($chatId) !== '') return false;
        }
        $amount=BudgetParser::unitlessCeiling($text);
        $skip=OptionalBudgetPromptService::isExplicitSkipText($text);
        try {
            $snapshot=ConversationStateRepository::budgetSnapshot($chatId,(int)MaxSearchApi::$statusStart);
        } catch (Throwable $e) {
            $snapshot=[];
        }
        $pending=$snapshot['pending_budget'] ?? [];
        $known=!empty($snapshot['budget']['max']);
        $changes=$resolved['value'] ?? null;
        if ($snapshot && !$known && !$pending && !$changes && OptionalBudgetPromptService::isEstimateText($text)
            && MaxSearchApi::getEditMode($chatId) === '') {
            OptionalBudgetPromptService::sendEstimateConfirmation($chatId);
            return true;
        }
        if ($amount !== null) {
            // A bare number cannot displace an existing confirmed budget.
            if ($known && !isset($amount['basis']) && !$pending) return false;
            if (isset($pending['basis'])) $amount['basis'] ??= $pending['basis'];
            if (isset($pending['scale']) && $amount['amount']===$pending['amount']) $amount['scale']=$pending['scale'];
            $changes=['budget.pending'=>$amount];
        } elseif ($skip) {
            if (!$pending) {
                if (!$snapshot) {
                    try {
                        $known=OptionalBudgetPromptService::budgetLine((array)MaxSearchApi::getAiSearchContext($chatId)) !== null;
                    } catch (Throwable $e) { return false; }
                }
                if ($known) return false;
                OptionalBudgetPromptService::sendSkippedConfirmation($chatId);
                return true;
            }
            $changes=['budget.pending'=>null];
        } elseif ($pending && isset($changes['budget.basis']) && !isset($changes['budget.max'])) {
            $pending['basis']=$changes['budget.basis'];
            $changes=['budget.pending'=>$pending];
        } elseif ($pending && !$changes) {
            $changes=BudgetParser::unitAnswer($text,$pending);
        }
        if (!$changes) return false;
        if ($pending && isset($changes['budget.max'])) {
            // Only the same figure inherits the pending basis. Neither a unit
            // nor a revised figure supplies a currency from the old budget.
            $figure=$pending['amount'];
            $value=$changes['budget.max'];
            $same = $value===$figure || (($pending['scale']??null)!==1
                && in_array($value, [$figure*1000, $figure*1000000], true));
            if ($same && isset($pending['basis'])) $changes['budget.basis'] ??= $pending['basis'];
            if (!isset($changes['budget.currency'])) {
                $scale = 1;
                foreach ([1000000,1000] as $factor) {
                    if (is_int($value) && $value%$factor===0 && intdiv($value,$factor)<=999) {
                        $scale=$factor;
                        break;
                    }
                }
                $pending=['amount'=>$scale===1?$value:intdiv($value,$scale)];
                if (isset($changes['budget.basis'])) $pending['basis']=$changes['budget.basis'];
                $pending['scale']=$scale;
                $changes=['budget.pending'=>$pending];
            }
        }

        try {
            $applied=NeedApplicationService::applyParameters($chatId,['budget_update'=>[
                'snapshot'=>$snapshot, 'changes'=>$changes,
            ]]);
        } catch (Throwable $e) {
            $applied=[];
        }
        if (empty($applied['budget'])) {
            IntegrationRegistry::messenger()->send($chatId,'Не удалось сохранить бюджет. Его можно повторить или сообщить менеджеру.');
        } elseif ($period !== null) {
            return AiMessageHandler::handleDepartureChoice($chatId,$period,'','date');
        } elseif (isset($changes['budget.pending'])) {
            OptionalBudgetPromptService::sendUnitClarification($chatId,$changes['budget.pending']);
        } elseif ($skip && !$known) {
            OptionalBudgetPromptService::sendSkippedConfirmation($chatId);
        } else {
            OptionalBudgetPromptService::sendSavedConfirmation($chatId,
                array_key_exists('budget.max',$changes) && $changes['budget.max']===null);
        }
        return true;
    }
}
