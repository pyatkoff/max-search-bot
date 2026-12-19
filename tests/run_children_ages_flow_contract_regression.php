<?php

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/services/ChildAgesParser.php';
require_once $root . '/services/ChildAgeValueContract.php';
$contract = json_decode((string)file_get_contents($root . '/docs/children-ages-flow-contract.json'), true);
$callback = (string)file_get_contents($root . '/actions/callbacks/WizardCallbackAction.php');
$handler = (string)file_get_contents($root . '/handlers/StateMessageHandler.php');
$view = (string)file_get_contents($root . '/services/DialogueView.php');
$state = (string)file_get_contents($root . '/services/DialogueStateMachine.php');
$edit = (string)file_get_contents($root . '/services/EditFlowService.php');
$resolver = (string)file_get_contents($root . '/services/NeedValueResolver.php');
$application = (string)file_get_contents($root . '/services/NeedApplicationService.php');
$ageParser = (string)file_get_contents($root . '/services/ChildAgesParser.php');
$valueContract = (string)file_get_contents($root . '/services/ChildAgeValueContract.php');
$failed = 0;

function childrenAgesContractCheck(string $name, bool $ok): void
{
    global $failed;
    if ($ok) { echo "PASS  {$name}\n"; return; }
    echo "FAIL  {$name}\n";
    $failed++;
}

$payloadMap = ['child_0'=>'0', 'child_1'=>'1', 'child_2'=>'2', 'child_3'=>'3'];

childrenAgesContractCheck('contract has stable flow schema', is_array($contract) && ($contract['schema_version'] ?? null) === 1 && ($contract['flow'] ?? null) === 'children_and_child_ages');
childrenAgesContractCheck('children payloads preserve exact decimal strings', ($contract['children']['storage_representation'] ?? null) === 'decimal_string' && ($contract['children']['payload_to_storage'] ?? null) === $payloadMap);
childrenAgesContractCheck('children target is update-only and fail-closed', ($contract['children']['target_application'] ?? null) === 'ExistingWizardStepApplicationService::apply' && !empty($contract['children']['target_update_existing_only']) && empty($contract['children']['target_insert_if_missing']) && empty($contract['children']['target_transition_on_failed_apply']));
childrenAgesContractCheck('ages use one comma-space joined status value', ($contract['child_ages']['storage_cardinality'] ?? null) === 'single_status_row' && ($contract['child_ages']['storage_representation'] ?? null) === 'comma_space_joined_decimal_string' && ($contract['child_ages']['storage_examples'] ?? null) === ['6', '3, 7', '0']);
childrenAgesContractCheck('age range and cardinality are explicit', ($contract['child_ages']['accepted_age_min'] ?? null) === 0 && ($contract['child_ages']['accepted_age_max'] ?? null) === 17 && !empty($contract['child_ages']['accepted_count_must_equal_children']));
childrenAgesContractCheck('ages target is update-only and fail-closed', ($contract['child_ages']['target_application'] ?? null) === 'ExistingWizardStepApplicationService::apply' && !empty($contract['child_ages']['target_update_existing_only']) && empty($contract['child_ages']['target_insert_if_missing']) && empty($contract['child_ages']['target_transition_on_failed_apply']));
childrenAgesContractCheck('resolver-to-storage projection is wired through application boundary', !empty($contract['child_ages']['target_projection_required']) && ($contract['child_ages']['resolver_output_representation'] ?? null) === 'integer_array' && ($contract['child_ages']['application_input_representation'] ?? null) === 'comma_space_joined_decimal_string' && ($contract['child_ages']['projection_contract'] ?? null) === 'ChildAgeValueContract::toStorage' && strpos($valueContract, 'public static function toStorage') !== false && strpos($application, 'ChildAgeValueContract::toStorage($storageValue, $childrenCount)') !== false);
childrenAgesContractCheck('canonical child-age parser is wired and legacy parser is not a handler owner', ($contract['child_ages']['parser_parity_contract'] ?? null) === 'ChildAgesParser::parse' && strpos($ageParser, 'class ChildAgesParser') !== false && strpos($handler, 'ChildAgeValueContract::parseLegacyInput') === false);
childrenAgesContractCheck('child callback migration preserves zero-children age value', !empty($contract['migration_readiness']['child_callback']['runtime_migration_allowed']) && !empty($contract['migration_readiness']['child_callback']['preserve_existing_child_age_value_when_zero']) && !empty($contract['migration_readiness']['child_callback']['fail_closed_on_missing_step']));
childrenAgesContractCheck('child-age runtime keeps bounded authorization and canonical application completion', !empty($contract['migration_readiness']['child_age_message']['runtime_migration_allowed']) && ($contract['migration_readiness']['child_age_message']['authorized_scope'] ?? null) === 'StateMessageHandler statusAge free-text branch only' && ($contract['migration_readiness']['child_age_message']['contract_production_green_pr'] ?? null) === 687 && !empty($contract['migration_readiness']['child_age_message']['canonical_resolver_application_completed']) && array_key_exists('blocker', $contract['migration_readiness']['child_age_message']) && $contract['migration_readiness']['child_age_message']['blocker'] === null && count((array)($contract['migration_readiness']['child_age_message']['completed_before_runtime'] ?? [])) === 4 && count((array)($contract['migration_readiness']['child_age_message']['required_before_runtime'] ?? [])) === 0);

foreach ($payloadMap as $payload => $value) {
    childrenAgesContractCheck("view exposes {$payload}", strpos($view, "'{$payload}'") !== false);
}
childrenAgesContractCheck('child callback no longer owns a direct value write', strpos($callback, 'MaxSearchApi::saveLastValue($chatId, MaxSearchApi::$statusChild, $child);') === false && ($contract['children']['current_application'] ?? null) === 'ExistingWizardStepApplicationService::apply');
childrenAgesContractCheck('zero children skip ages and continue to stars', strpos($callback, 'if ((int)$child === 0)') !== false && strpos($callback, "EditFlowService::finishIfNeeded(\$chatId, 'tourists')") !== false && strpos($callback, 'MaxSearchApi::showStarsButtons($chatId)') !== false);
childrenAgesContractCheck('positive children open age input with exact count', strpos($callback, 'MaxSearchApi::showAgeButtons($chatId, (int)$child)') !== false);
childrenAgesContractCheck('children callback remains under shared forward guard', strpos($callback, "InteractionGuard::synchronized(\$chatId, 'wizard.forward'") !== false && strpos($state, "if (strpos(\$payload, 'child_') === 0) return 'children';") !== false);

childrenAgesContractCheck('current age parser bounds every value to 0 through 17', strpos($ageParser, 'if ($age < 0 || $age > 17) return null;') !== false);
childrenAgesContractCheck('current age parser requires exact child count', strpos($ageParser, 'if (count($ages) !== $childrenCount) return null;') !== false);
childrenAgesContractCheck('current age parser rejects numeric date/range pairs', strpos($ageParser, "preg_match('/\\b\\d{1,2}\\s*[-–—\\/.]\\s*\\d{1,2}\\b/u', \$lower)") !== false);
childrenAgesContractCheck('current age storage uses exact projector through canonical update-only application', strpos($handler, 'ChildAgeValueContract::toStorage') === false && strpos($handler, 'MaxSearchApi::saveLastValue($chat_id,MaxSearchApi::$statusAge') === false && strpos($application, 'ChildAgeValueContract::toStorage($storageValue, $childrenCount)') !== false && ($contract['child_ages']['current_application'] ?? null) === 'NeedApplicationService::resolveAndApplyExistingWizardStep -> ExistingWizardStepApplicationService::apply');
childrenAgesContractCheck('valid ages finish tourists edit or continue to stars', strpos($handler, "EditFlowService::finishIfNeeded(\$chat_id,'tourists')") !== false && strpos($handler, 'MaxSearchApi::showStarsButtons($chat_id)') !== false);
childrenAgesContractCheck('deterministic child-age resolver requires child-count context', strpos($resolver, "if (\$field === 'child_ages')") !== false && strpos($resolver, "\$childrenCount = (int)(\$context['children'] ?? 0);") !== false);
childrenAgesContractCheck('wizard child ages use canonical resolver/application path with child-count context', strpos($handler, "'child_ages',") !== false && strpos($handler, "['children'=>\$childCount]") !== false && strpos($handler, 'NeedApplicationService::resolveAndApplyExistingWizardStep(') !== false);

childrenAgesContractCheck('state machine owns conditional children progression', strpos($state, "'children' => ['child_ages', 'stars']") !== false && strpos($state, "'child_ages' => ['stars']") !== false);
childrenAgesContractCheck('back transitions preserve children and age structure', strpos($state, "'child_ages' => ['children']") !== false && strpos($state, "'stars' => ['children', 'child_ages']") !== false);
childrenAgesContractCheck('tourists edit owns adults children and ages together', strpos($edit, "case 'tourists': return [MaxSearchApi::\$statusAdults, MaxSearchApi::\$statusChild, MaxSearchApi::\$statusAge];") !== false);

childrenAgesContractCheck('child callback and free-text ages both check application', !empty($contract['children']['current_application_result_is_checked']) && !empty($contract['child_ages']['current_application_result_is_checked']) && !empty($contract['migration_readiness']['child_age_message']['runtime_migration_completed']));

// Synthetic parser-to-storage examples. A shared age is explicit evidence for
// each already known child, never permission to infer or replace the party.
$sharedAgeCases = [
    ['plural child age', 'Детям по 7 лет.', 2, [7, 7]],
    ['both children without repeated unit', 'Обоим по 9', 2, [9, 9]],
    ['both girls', 'Обеим по 6 лет', 2, [6, 6]],
    ['each of three known children', 'Каждому 5 лет', 3, [5, 5, 5]],
    ['explicit child noun', 'Каждому ребёнку 4 года', 2, [4, 4]],
    ['shared zero age is preserved', 'Детям по 0 лет', 2, [0, 0]],
    ['compound infant age stays one child', '1 год 11 месяцев', 1, [1]],
    ['mixed explicit units stay distinct', '5 лет, 7 месяцев', 2, [5, 0]],
    ['years and months for one', '8 лет и 5 месяцев', 1, [8]],
    ['years and months for siblings', '8 лет и 5 месяцев', 2, [8, 0]],
    ['short sibling ages', '8 и 5 мес.', 2, [8, 0]],
    ['infant last', '12, 8, 5 месяцев', 3, [12, 8, 0]],
    ['infant first', 'до года и 6 лет', 2, [0, 6]],
    ['under one', 'до года', 1, [0]],
    ['months above year', '8, 19 месяцев', 2, [8, 1]],
    ['ordinary two-age list remains a list', '1 12 лет', 2, [1, 12]],
];
foreach ($sharedAgeCases as [$label, $text, $count, $expected]) {
    $actual = ChildAgesParser::parse($text, $count);
    childrenAgesContractCheck($label . ' resolves exact ages', $actual === $expected);
    childrenAgesContractCheck($label . ' retains comma-space storage',
        is_array($actual) && ChildAgeValueContract::toStorage($actual, $count) === implode(', ', $expected));
}

foreach ([
    ['no implicit years for a single child', '8 и 5 месяцев', 1],
    ['no extra child', '8, 5 месяцев', 3],
    ['negation cannot become zero', 'не до года', 1],
    ['ambiguous range', '8-10, 5 месяцев', 2],
    ['invalid older sibling', '18, до года', 2],
    ['no implicit age from a date', 'вылет 8, 5 месяцев', 2],
    ['a single number never fills two ages', '7', 2],
    ['no child count is invented', 'Обоим по 7', 0],
    ['both contradicts one saved child', 'Обоим по 7', 1],
    ['both cannot fill three children', 'Обоим по 7', 3],
    ['plural children contradicts one saved child', 'Детям по 7 лет', 1],
    ['age range remains ambiguous', 'Детям по 7-9 лет', 2],
    ['age alternative remains ambiguous', 'Обоим по 7 или 9 лет', 2],
    ['different ages are not a shared-age answer', 'Детям по 7 и 9 лет', 2],
    ['negation is not affirmative age evidence', 'Не обоим по 7 лет', 2],
    ['future age is not current age', 'Обоим будет по 7 лет', 2],
    ['approximate age needs clarification', 'Каждому почти 7 лет', 2],
    ['night count is not an age', 'Обоим по 7 ночей', 2],
    ['shared months are not guessed as years', 'Обоим по 7 месяцев', 2],
    ['out of range shared age stays invalid', 'Детям по 18 лет', 2],
    ['negative shared age stays invalid', 'Каждому -1 год', 2],
    ['additional trip facts are not swallowed', 'Детям по 7 лет, вылет 12 декабря', 2],
    ['compound infant age cannot invent a second child', '1 год 11 месяцев', 2],
    ['count-first shorthand is not one child age', '1 12 лет', 1],
] as [$label, $text, $count]) {
    childrenAgesContractCheck($label, ChildAgesParser::parse($text, $count) === null);
}

echo "\n--------------------------\n";
echo $failed === 0 ? "CHILDREN/AGES FLOW CONTRACT: OK\n" : "CHILDREN/AGES FLOW CONTRACT: FAIL ({$failed})\n";
exit($failed === 0 ? 0 : 1);
