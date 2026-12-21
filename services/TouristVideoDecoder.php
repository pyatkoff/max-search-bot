<?php
declare(strict_types=1);

/** Offline only. Neither an untrusted filename nor a media URL is passed to FFmpeg. */
final class TouristVideoDecoder
{
    private const FRAMES = 8;
    private const MAX_IMAGE = 393216;
    private const MAX_SECONDS = 180;
    private const VIDEO = ['h264','hevc','av1','vp8','vp9','mpeg4','mpeg2video'];
    private const AUDIO = ['aac','aac_latm','mp3','mp2','opus','vorbis','ac3','eac3','pcm_s16le','pcm_s16be','alac'];

    /** @return array{frames:list<string>,audio:?string,duration:float}|null */
    public static function decode(string $bytes, float $deadline): ?array
    {
        if (!is_finite($deadline) || $deadline <= microtime(true) || strlen($bytes) > 16777216
            || !function_exists('proc_open') || !function_exists('proc_close')) return null;
        $format = self::container($bytes);
        if ($format === null) return null;
        foreach (['/usr/bin/ffmpeg','/usr/bin/ffprobe','/usr/bin/prlimit','/usr/bin/timeout'] as $exe) {
            if (!is_executable($exe)) return null;
        }

        $deadline = min($deadline, microtime(true)+6);
        $input = $probe = $images = $audio = null;
        try {
            $input = self::buffer();
            if (fwrite($input, $bytes) !== strlen($bytes) || !rewind($input)) return null;
            // Seekable fd: supports moov at the end of MP4. No file/http/concat protocols,
            // no automatic playlist demuxer and no QuickTime external track references.
            $source = ['-protocol_whitelist','fd','-fd','0','-max_streams','16','-threads','1',
                '-max_pixels','8294400','-codec_whitelist',implode(',', [...self::VIDEO,...self::AUDIO,'libdav1d','libopus']),
                '-f',$format];
            if ($format === 'mov') array_push($source, '-enable_drefs','0','-use_absolute_path','0');
            $probe = self::buffer();
            $args = [...$source, '-show_entries',
                'format=duration:stream=index,codec_type,codec_name,duration,width,height,avg_frame_rate:stream_disposition=attached_pic',
                '-of','json','-i','fd:'];
            if (!self::run('/usr/bin/ffprobe', $args, [0=>$input,1=>$probe], $deadline) || !rewind($input)) return null;
            $info = json_decode(self::read($probe, 32768), true, 12, JSON_THROW_ON_ERROR);
            $duration = (float)($info['format']['duration'] ?? 0);
            $video = $sound = null;
            foreach ($info['streams'] ?? [] as $stream) {
                if (($stream['codec_type'] ?? '') === 'video' && empty($stream['disposition']['attached_pic'])) {
                    $video ??= $stream;
                } elseif (($stream['codec_type'] ?? '') === 'audio') {
                    $sound ??= $stream;
                }
                $duration = max($duration, (float)($stream['duration'] ?? 0));
            }
            $width = (int)($video['width'] ?? 0);
            $height = (int)($video['height'] ?? 0);
            if ($duration <= 0 || $duration > self::MAX_SECONDS || !is_finite($duration)
                || min($width,$height) < 2 || max($width,$height) > 4096 || $width*$height > 8294400
                || !in_array($video['codec_name'] ?? '', self::VIDEO, true)
                || ($sound && !in_array($sound['codec_name'] ?? '', self::AUDIO, true))) return null;

            // Eight chronological frames, from the first to just before the end.
            // Decode sound in the same pass, including the tail after the last sample.
            [$rate, $base] = array_pad(explode('/', (string)($video['avg_frame_rate'] ?? '')), 2, '0');
            $frameTime = (int)$rate>0 ? (int)$base/(int)$rate : 0;
            $tail = min($duration*.5, max($frameTime*1.05, min(.25,$duration*.1)));
            $step = sprintf('%.6F', max(.04, ($duration-$tail)/(self::FRAMES-1)));
            $filter = "select='gte(t-start_t,selected_n*$step)',"
                ."scale='min(768,iw)':'min(768,ih)':force_original_aspect_ratio=decrease:force_divisible_by=2,"
                .'setsar=1,format=yuvj420p';
            $images = self::buffer();
            $fds = [0=>$input,1=>$images];
            $args = ['-nostdin','-xerror','-filter_threads','1', ...$source,'-t',(string)self::MAX_SECONDS,'-i','fd:',
                '-map','0:'.(int)$video['index'],'-map_metadata','-1','-map_metadata:s','-1','-map_chapters','-1',
                '-vf',$filter,'-fps_mode','vfr',
                '-frames:v',(string)self::FRAMES,'-threads','1','-c:v','mjpeg','-q:v','3','-f','image2pipe','pipe:1'];
            if ($sound) {
                $fds[3] = $audio = self::buffer();
                array_push($args, '-map','0:'.(int)$sound['index'],'-map_metadata','-1','-map_metadata:s','-1',
                    '-map_chapters','-1','-ac','1','-ar','16000',
                    '-c:a','libmp3lame','-b:a','48k','-f','mp3','pipe:3');
            }
            if (!self::run('/usr/bin/ffmpeg', $args, $fds, $deadline)) return null;
            $frames = self::frames(self::read($images, self::FRAMES*self::MAX_IMAGE));
            $mp3 = $audio ? self::read($audio, 1200000) : null;
            if (!$frames || ($mp3 !== null && (strlen($mp3)<128 || !str_starts_with($mp3,'ID3')))
                || microtime(true)>=$deadline) return null;
            return ['frames'=>$frames,'audio'=>$mp3,'duration'=>$duration];
        } catch (Throwable $unavailable) {
            return null;
        } finally {
            foreach ([$input,$probe,$images,$audio] as $handle) if (is_resource($handle)) fclose($handle);
        }
    }

    /** Candidate demuxer only. Never trust a signature in place of probing and decoding. */
    public static function container(string $data): ?string
    {
        if (strlen($data)<16) return null;
        if (in_array(substr($data,4,4), ['ftyp','moov','free','wide','mdat'], true)) return 'mov';
        if (str_starts_with($data,"\x1A\x45\xDF\xA3")) return 'matroska';
        if (strlen($data)>=564 && $data[0]==="\x47" && $data[188]==="\x47" && $data[376]==="\x47") return 'mpegts';
        return null;
    }

    private static function run(string $binary, array $args, array $fds, float $deadline): bool
    {
        $remaining = $deadline-microtime(true);
        if ($remaining<.005) return false;
        $cmd = ['/usr/bin/timeout','-s','KILL',sprintf('%.6F',$remaining),
            '/usr/bin/prlimit','--as=805306368','--cpu=6','--fsize=3145728','--core=0','--',
            $binary,'-v','error','-max_alloc','67108864', ...$args];
        $fds[2] = ['file','/dev/null','w'];
        $proc = @proc_open($cmd, $fds, $pipes, '/', ['LC_ALL'=>'C','OPENBLAS_NUM_THREADS'=>'1','MALLOC_ARENA_MAX'=>'2']);
        return is_resource($proc) && proc_close($proc) === 0 && microtime(true)<$deadline;
    }

    /** Unlink empty private files before any bytes are written, including on abrupt termination. */
    private static function buffer()
    {
        $file = @tmpfile();
        if (!$file || !@unlink(stream_get_meta_data($file)['uri'])) throw new RuntimeException('private_buffer');
        return $file;
    }

    private static function read($file, int $max): string
    {
        if (!rewind($file)) throw new RuntimeException('rewind');
        $data = stream_get_contents($file, $max+1);
        if (!is_string($data) || strlen($data)>$max) throw new RuntimeException('overflow');
        return $data;
    }

    private static function frames(string $bytes): array
    {
        $frames = [];
        for ($offset=0; $offset<strlen($bytes); $offset=$end+2) {
            $end = strpos($bytes, "\xFF\xD9", $offset);
            if ($end===false || $end+2-$offset>self::MAX_IMAGE || count($frames)>=self::FRAMES
                || substr($bytes,$offset,2)!=="\xFF\xD8") return [];
            $frames[] = substr($bytes, $offset, $end+2-$offset);
        }
        return $frames;
    }
}
