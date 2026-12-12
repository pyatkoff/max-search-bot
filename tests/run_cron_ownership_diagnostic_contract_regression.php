<?php

declare(strict_types=1);

$root=dirname(__DIR__);
$workflow=(string)file_get_contents($root.'/.github/workflows/cron-ownership-diagnostic.yml');
$publish=(string)file_get_contents($root.'/.github/workflows/publish-conversation-diagnostics.yml');
$recovery=(string)file_get_contents($root.'/.github/workflows/restore-live-runtime.yml');

function cronOwnershipAssert(bool $condition,string $message):void
{
    if(!$condition){fwrite(STDERR,"FAIL: {$message}\n");exit(1);}
}

cronOwnershipAssert(!is_file($root.'/.github/workflows/activate-new-cron-owner.yml'),'one-time cron activation workflow must stay retired');
$required=['workflow_dispatch:','DEPLOY_SSH_KEY','STANDBY_DEPLOY_SSH_KEY','crontab -l','cron_followup\\.php','metrika_queue\\.php','${label}_BOT_CRON_COUNT=${count}','inspect "$RUNNER_TEMP/prod_key" "$DEPLOY_USER@$DEPLOY_HOST" LEGACY','inspect "$RUNNER_TEMP/standby_key" "$STANDBY_DEPLOY_USER@$STANDBY_DEPLOY_HOST" NEW'];
foreach($required as $needle){cronOwnershipAssert(str_contains($workflow,$needle),'missing cron diagnostic contract: '.$needle);}
foreach(['crontab -r','crontab -u','| crontab','systemctl','service ','kill ','rm -','sed -i'] as $forbidden){cronOwnershipAssert(!str_contains($workflow,$forbidden),'cron diagnostic remains read-only: '.$forbidden);}

foreach(['LEGACY_FOLLOWUP_CRON_COUNT=','NEW_FOLLOWUP_CRON_COUNT=1','BOT_CRON_OWNERSHIP=NEW_ONLY','MAX_SHADOW_MODE=OFF','MAX_NEW_ONLY_HEALTH=OK','tools/lead_bridge_probe.php','/var/www/anytoour/data/www/app.anytoour.ru/cron_followup.php'] as $needle){cronOwnershipAssert(str_contains($recovery,$needle),'canonical recovery must preserve cron ownership safety: '.$needle);}
cronOwnershipAssert(str_contains($recovery,'subscription_count') && str_contains($recovery,'!==1'),'canonical recovery must require one MAX subscription');
cronOwnershipAssert(!str_contains($recovery,'healthy_cutover_dual'),'canonical recovery must not accept dual MAX ownership');

foreach(['cron_metrika','metrika_offline_queue.csv','metrika_offline_processing.csv','metrika_upload.log','metrika_delivery_diagnostic.txt'] as $needle){cronOwnershipAssert(str_contains($publish,$needle),'production diagnostics must capture Metrika delivery evidence: '.$needle);}
cronOwnershipAssert(str_contains($publish,'cp architecture_inventory.json ops_status.json autopilot_snapshot.json metrika_delivery_diagnostic.txt "$out_dir/"'),'fresh Metrika diagnostic must survive diagnostics branch checkout');
cronOwnershipAssert(str_contains($publish,'path: ${{ runner.temp }}/production-diagnostics-out/metrika_delivery_diagnostic.txt'),'artifact upload must use the fresh staged Metrika diagnostic');


$step=explode('      - name: Inspect legacy and new crontabs read-only',$workflow,2)[1]??'';
cronOwnershipAssert(preg_match('/^        run: \|\n((?:^ {10}[^\n]*\n|^\n)+)/m',$step,$body)===1,'extract cron ownership inspection shell');
$inspection=preg_replace('/^ {10}/m','',$body[1]);
$harness=<<<'BASH'
set -euo pipefail
export RUNNER_TEMP="$(mktemp -d)"
trap 'rm -rf "$RUNNER_TEMP"' EXIT
export DEPLOY_USER=fixture STANDBY_DEPLOY_USER=fixture DEPLOY_HOST=legacy STANDBY_DEPLOY_HOST=new
export CRON_CASE="$2"
crontab() {
  [[ "$#" -eq 1 && "$1" == '-l' ]] || return 9
  if [[ "$CRON_HOST" == fixture@legacy ]]; then
    if [[ "$CRON_CASE" == 'read-error' ]]; then
      printf '%s\n' 'could not read crontab' >&2
      return 1
    fi
    if [[ "$CRON_CASE" == 'no-table' ]]; then
      printf 'no crontab for %s\n' "$(id -un)" >&2
      return 1
    fi
    printf '%s\n' '  # */5 * * * * /usr/bin/php /srv/cron_followup.php' '# /srv/metrika_queue.php'
  else
    printf '%s\n' '*/5 * * * * /usr/bin/php /srv/cron_followup.php'
  fi
}
ssh() {
  local target="${@: -2:1}"
  [[ "$target" == fixture@legacy || "$target" == fixture@new ]] || return 9
  if [[ "$CRON_CASE" == 'both-ssh-error' ||
        ( "$target" == fixture@legacy && "$CRON_CASE" == 'ssh-error' ) ||
        ( "$target" == fixture@new && "$CRON_CASE" == 'new-ssh-error' ) ]]; then
    return 255
  fi
  CRON_HOST="$target" bash -c "${@: -1}"
}
export -f crontab ssh
bash -c "$1"
BASH;
foreach (['comments','no-table','read-error','ssh-error','new-ssh-error','both-ssh-error'] as $case) {
    $lines=[];
    exec('bash -c '.escapeshellarg($harness).' -- '.escapeshellarg($inspection).' '.escapeshellarg($case).' 2>&1',$lines,$status);
    $output=implode("\n",$lines);
    if ($case==='comments'||$case==='no-table') {
        cronOwnershipAssert($status===0 && str_contains($output,'LEGACY_BOT_CRON_COUNT=0')
            && str_contains($output,'BOT_CRON_OWNERSHIP=NEW_ONLY'),'verified absence in '.$case);
    } else {
        $legacyResult=$case==='new-ssh-error'?'LEGACY_BOT_CRON_COUNT=0':'LEGACY_BOT_CRON_READ=UNKNOWN';
        $newResult=in_array($case,['new-ssh-error','both-ssh-error'],true)?'NEW_BOT_CRON_READ=UNKNOWN':'NEW_BOT_CRON_COUNT=1';
        cronOwnershipAssert($status!==0 && !str_contains($output,'BOT_CRON_OWNERSHIP=')
            && str_contains($output,$legacyResult) && str_contains($output,$newResult),
            'both host observations survive without an ownership verdict in '.$case);
    }
}

$probe='set -euo pipefail; count="$(printf "" | grep -Ec "cron_followup\\.php" || true)"; [[ "$count" == "0" ]]';
exec('bash -c '.escapeshellarg($probe),$out,$code);
cronOwnershipAssert($code===0,'zero-match cron counting behavior remains pipefail-safe');

echo "cron ownership diagnostic/canonical recovery contract OK\n";
