<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit;

require_once __DIR__.'/../services/TouristVideoDecoder.php';

function touristDecoderCheck(bool $ok, string $test): void
{
    if (!$ok) throw new RuntimeException("Video decoder failed: $test");
}

/** Synthetic, deterministic frames and optional tone. No real media, credentials or URLs. */
function touristDecoderFixture(bool $audio = true, bool $webm = false, int $seconds = 3, bool $ts = false): string
{
    $file = tmpfile();
    $command = ['/usr/bin/ffmpeg', '-nostdin', '-v', 'error', '-f', 'lavfi', '-i',
        $seconds>10 ? "color=c=red:size=64x64:rate=1:duration=$seconds" : "testsrc2=size=864x486:rate=8:duration=$seconds"];
    if ($audio) array_push($command, '-f', 'lavfi', '-i', "sine=frequency=600:duration=$seconds");
    array_push($command, '-threads:v', '1', '-c:v', $webm ? 'libvpx' : 'libx264');
    if (!$webm) array_push($command, '-preset', 'ultrafast');
    if ($audio) array_push($command, '-c:a', $webm ? 'libopus' : 'aac');
    array_push($command, '-metadata','title=fixture-metadata', '-f', $ts ? 'mpegts' : ($webm ? 'webm' : 'mp4'),
        '-fd', '1', 'fd:');
    $process = proc_open($command, [0=>['file','/dev/null','r'], 1=>$file, 2=>STDERR], $pipes,
        '/', ['LC_ALL'=>'C', 'OPENBLAS_NUM_THREADS'=>'1']);
    touristDecoderCheck(is_resource($process) && proc_close($process) === 0, 'synthetic input');
    rewind($file);
    $bytes = stream_get_contents($file);
    fclose($file);
    return $bytes;
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) return;
foreach (['', str_repeat('x', 16777217), "#EXTM3U\nfile:///etc/hosts", "ffconcat version 1.0\nfile /etc/hosts",
    "\x00\x00\x00\x10ftypmp42\x00\x00\x00\x00#EXTM3U\nhttps://invalid.test/video",
    "\x1A\x45\xDF\xA3#EXTM3U\nfile:///etc/hosts"] as $invalid) {
    touristDecoderCheck(TouristVideoDecoder::decode($invalid, microtime(true)+2) === null, 'invalid or indirect media');
}
if (!is_executable('/usr/bin/ffmpeg') || !is_executable('/usr/bin/ffprobe')) {
    echo "Video rejection checks passed. Decoder fixtures skipped (FFmpeg unavailable).\n";
    exit(0);
}
$sample = touristDecoderFixture();
touristDecoderCheck(TouristVideoDecoder::decode($sample, microtime(true)-1) === null, 'expired');
touristDecoderCheck(TouristVideoDecoder::decode($sample, INF) === null, 'unbounded');
touristDecoderCheck(TouristVideoDecoder::decode($sample, microtime(true)+0.001) === null, 'deadline');
$result = TouristVideoDecoder::decode($sample, microtime(true)+5);
touristDecoderCheck(is_array($result) && abs($result['duration']-3) < 0.1, 'MP4 duration with moov at tail');
touristDecoderCheck(count($result['frames']) === 8 && count(array_unique($result['frames'])) === 8, 'sampled timeline');
foreach ($result['frames'] as $image) {
    $meta = getimagesizefromstring($image);
    touristDecoderCheck(($meta[2] ?? null) === IMAGETYPE_JPEG && $meta[0] === 768 && $meta[1] === 432
        && strlen($image) <= 393216, 'bounded JPEG');
}
touristDecoderCheck(str_starts_with($result['audio'], 'ID3') && strlen($result['audio']) >= 17900
    && strlen($result['audio']) < 20500, 'three complete seconds of 48k mono MP3');
touristDecoderCheck(str_contains($sample, 'fixture-metadata') && !str_contains($result['audio'], 'fixture-metadata'),
    'container metadata discarded');
$silent = TouristVideoDecoder::decode(touristDecoderFixture(false, true), microtime(true)+5);
touristDecoderCheck(is_array($silent) && $silent['audio'] === null && count($silent['frames']) === 8, 'silent WebM');
$ts = TouristVideoDecoder::decode(touristDecoderFixture(ts: true), microtime(true)+5);
touristDecoderCheck(count($ts['frames'] ?? []) === 8 && isset($ts['audio']), 'joined TS segments');
touristDecoderCheck(TouristVideoDecoder::decode(touristDecoderFixture(false, false, 181), microtime(true)+5) === null,
    'reject overlong even when byte size is small');
echo "Tourist video decoder regression passed.\n";
