<?php
declare(strict_types=1);

namespace GhostLab;

if (PHP_SAPI !== 'cli') exit;

/** Offline replay on a frozen, admitted input. No transport, persistence or delivery is installed here. */
final class DraftRouter
{
    /**
     * Supply canonical preflight (including explicit stop) and quick decisions from the same input.
     * Transport gets (provider, modelInput, remainingMs, cancelled) and must enforce both limits.
     * Return a normalized proposal or a definite _error. Validation must check the full contract,
     * evidence and grounded facts. Current checks (revision, inputId). Times use monotonic ms.
     * Keep fallback disabled in paired tests. Input hash is private and covers the common input,
     * not the provider's final wire payload. Attempts contain no text.
     */
    public static function run(array $packet, callable $transport, callable $validate, callable $current,
        int $deadlineMs, string $primary='sol', bool $allowSolFallback=false, ?array $quick=null,
        ?callable $clock=null): array
    {
        $context=$packet['context']??null;
        $id=$context['as_of_message_id']??null;
        if (!in_array($primary,['sol','basalt'],true) || ($packet['ok']??null)!==true
            || !isset($packet['revision']) || !array_key_exists('preflight',$packet) || !is_array($context)
            || !is_int($id) || $id<1 || !is_string($packet['instructions']??null)
            || !is_array($packet['image_inputs']??null) || !is_array($context['messages']??null)) {
            throw new \InvalidArgumentException('invalid replay input');
        }
        $messages=$context['messages'];
        $last=end($messages);
        if (!array_is_list($messages) || ($last['id']??null)!==$id || ($last['sender_type']??null)!=='customer')
            throw new \InvalidArgumentException('unexpected replay tail');
        $input=['instructions'=>$packet['instructions'],'context'=>$context,'image_inputs'=>$packet['image_inputs']];
        $hash=hash('sha256',json_encode([$packet['revision'],$input],JSON_THROW_ON_ERROR));
        $clock ??= static fn(): int => intdiv(hrtime(true),1_000_000);
        $guard=static function () use ($current,$packet,$id,$clock,$deadlineMs): ?string {
            static $stale=false;
            if ($stale || $current($packet['revision'],$id)!==true) { $stale=true; return 'stale'; }
            return $clock()>=$deadlineMs ? 'expired' : null;
        };
        $attempts=[];
        $finish=static function (string $status, ?string $source=null, ?array $proposal=null)
            use (&$attempts,$primary,$hash): array {
            return compact('status','source','proposal','attempts','primary') + ['input_sha256'=>$hash];
        };
        $isValid=static fn($p): bool => is_array($p) && is_bool($p['should_draft']??null)
            && !array_key_exists('_error',$p) && $validate($p,$context)===true;

        if ($stop=$guard()) return $finish($stop);
        $preflight=$packet['preflight'];
        if ($preflight!==null || ($quick['immediate']??false)===true) {
            $p=$preflight??($quick['proposal']??null);
            if (!$isValid($p)) return $finish('invalid');
            if ($stop=$guard()) return $finish($stop);
            return $finish($p['should_draft']?'ready':'no_draft',$preflight!==null?'preflight':'quick',$p);
        }

        $fallback=$primary==='basalt' && $allowSolFallback;
        foreach ($fallback?['basalt','sol']:[$primary] as $provider) {
            if ($stop=$guard()) return $finish($stop);
            $start=$clock();
            $remaining=$deadlineMs-$start;
            if ($remaining<=0) return $finish('expired');
            // Reserve half for Sol only in the failover experiment.
            $budget=$fallback && $provider==='basalt' ? max(1,intdiv($remaining,2)) : $remaining;
            $cancel=static fn(): bool => $guard()!==null || $clock()>=$start+$budget;
            $payload=$input;
            try {
                $p=$transport($provider,$payload,$budget,$cancel);
            } catch (\Throwable) {
                $p=null; // An indeterminate attempt is not evidence that a retry is safe.
            }
            $stop=$guard();
            $elapsed=$clock()-$start;
            $status=match (true) {
                $stop!==null => $stop,
                $p===null => 'unknown',
                is_array($p) && count($p)===1
                    && in_array($p['_error']??null,['provider_timeout','provider_unavailable'],true) => $p['_error'],
                $elapsed>=$budget => 'expired',
                !$isValid($p) => 'invalid',
                default => $p['should_draft']?'ready':'no_draft',
            };
            $attempts[]=['provider'=>$provider,'status'=>$status,'elapsed_ms'=>$elapsed];
            if (in_array($status,['ready','no_draft'],true)) {
                if ($stop=$guard()) return $finish($stop);
                return $finish($status,$provider,$p);
            }
            if ($provider!=='basalt' || !$fallback || !in_array($status,['provider_timeout','provider_unavailable'],true)) {
                return $finish($status);
            }
        }
        throw new \LogicException('unexpected replay route');
    }
}
