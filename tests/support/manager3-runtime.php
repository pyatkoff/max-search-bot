<?php
declare(strict_types=1);
// Only copied into the temporary HTTP fixture. Never resolve a real account.
if (PHP_SAPI !== 'cli-server' || $_SERVER['REMOTE_ADDR'] !== '127.0.0.1'
    || ini_get('open_basedir') !== __DIR__ || !getenv('PIN')) exit;
require __DIR__.'/Runtime.php';
Manager3Runtime::serve(__DIR__.'/bundle', getenv('PIN'), static function(): Manager3ReadPortV1 {
    if (isset($_COOKIE['anytour_manager_panel']) || class_exists('ManagerHttp', false)
        || class_exists('ConversationDb', false) || class_exists('Manager3ReadApp', false)) throw new LogicException();
    if (($_COOKIE['synthetic'] ?? '') !== 'one') throw new Manager3ReadDenied('denied',401);
    return new class implements Manager3ReadPortV1 {
        public function session(): array {
            if (is_file(__DIR__.'/revoked')) throw new Manager3ReadDenied('denied',403);
            return ['ok'=>true,'actorId'=>7,'csrf'=>'synthetic-csrf','binding'=>str_repeat('a',64)];
        }
        private function admit(string $csrf, string $binding, int $id): void {
            $s = $this->session();
            if ($id !== 9 || $csrf !== $s['csrf'] || $binding !== $s['binding']) throw new Manager3ReadDenied('denied',403);
        }
        private function detail(): array {
            return ['id'=>9,'project_key'=>'anytour','channel'=>'max','display_name'=>'Synthetic'];
        }
        public function inbox(string $csrf, string $binding): array {
            $this->admit($csrf,$binding,9);
            return ['ok'=>true,'viewer_id'=>7,'has_more'=>false,'conversations'=>[$this->detail()+[
                'last_preview_text'=>'Synthetic','priority_reason'=>null,'next_action'=>null]]];
        }
        public function conversation(string $csrf, string $binding, int $id): array {
            $this->admit($csrf,$binding,$id);
            return ['ok'=>true,'viewer_id'=>7,'conversation'=>$this->detail(),'current_source_id'=>null,
                'ghost_audit'=>null,'history'=>['mode'=>'tail','has_more'=>false],'messages'=>[]];
        }
        public function attachment(string $csrf,string $binding,int $id,int $message,int $index,string $revision): array {
            $this->admit($csrf,$binding,$id);
            if ([$message,$index,$revision] !== [11,0,str_repeat('b',64)]) throw new Manager3ReadDenied('denied',403);
            $stream = fopen('php://memory','w+');
            $size = fwrite($stream,'Synthetic file');
            rewind($stream);
            return ['stream'=>$stream,'size'=>$size,'mime'=>'application/octet-stream'];
        }
    };
});
