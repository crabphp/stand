<?php

// A stand-in for `bia --stdio`: speaks its protocol with scripted answers.
declare(strict_types=1);

if (($argv[1] ?? '') === 'models') {
    echo json_encode(['current' => 'fake/one', 'effort' => 'high', 'models' => ['fake/one', 'fake/two', 'other/three'], 'efforts' => ['default', 'low', 'high'], 'errors' => new stdClass()]), "\n";
    exit(0);
}
$option = static function (string $name) use ($argv): ?string {
    $at = array_search($name, $argv, true);
    return $at === false ? null : ($argv[$at + 1] ?? null);
};
$resume = null;
foreach ($argv as $i => $argument) {
    if ($argument === '--resume') {
        $resume = $argv[$i + 1] ?? null;
    }
}
$out = static function (array $event): void {
    fwrite(STDOUT, json_encode($event) . "\n");
    fflush(STDOUT);
};
$session = $resume;
$out(['type' => 'ready', 'session' => $session, 'model' => 'fake/model', 'workspace' => getcwd()]);
while (($line = fgets(STDIN)) !== false) {
    $input = json_decode($line, true);
    if (($input['type'] ?? '') !== 'message') {
        continue;
    }
    if ($session === null) {
        $session = 'session-' . getmypid();
        $out(['type' => 'session', 'id' => $session]);
    }
    $text = (string) $input['text'];
    if (str_contains($text, 'FAILME')) {
        $out(['type' => 'turn']);
        $out(['type' => 'error', 'message' => 'The model provider answered 503.']);
        $out(['type' => 'idle']);
        continue;
    }
    if ($text === '/standup') {
        $out(['type' => 'note', 'text' => 'Nothing new today']);
        $out(['type' => 'idle']);
        continue;
    }
    if ($text === 'ask') {
        $out(['type' => 'question', 'id' => 1, 'text' => 'Tea or coffee?', 'choices' => [['label' => 'Tea', 'detail' => ''], ['label' => 'Coffee', 'detail' => '']]]);
        $answer = json_decode((string) fgets(STDIN), true);
        $out(['type' => 'answered', 'id' => 1]);
        $text = 'You chose ' . ($answer['text'] ?? '?');
        $out(['type' => 'text_delta', 'text' => $text, 'data' => []]);
    } elseif ($text === 'tools') {
        $out(['type' => 'text_delta', 'text' => 'Looking', 'data' => []]);
        $out(['type' => 'tool_call', 'text' => '', 'data' => ['name' => 'search']]);
        $out(['type' => 'completed', 'text' => '', 'data' => ['finish_reason' => 'tool_calls']]);
        $out(['type' => 'tool_result', 'name' => 'search', 'ok' => true, 'text' => 'hit']);
        $text = 'Found it, it costs $5';
        $out(['type' => 'text_delta', 'text' => $text, 'data' => []]);
    } elseif ($text === 'slow') {
        $out(['type' => 'text_delta', 'text' => 'Echo: slow hello', 'data' => []]);
        usleep(1_600_000); // past a second: the reply is shown, then edited
        $text = 'Echo: slow hello world';
        $out(['type' => 'text_delta', 'text' => ' world', 'data' => []]);
    } elseif ($text === 'args') {
        $at = array_search('--mcp-config', $argv, true);
        $config = $at === false ? null : json_decode((string) file_get_contents($argv[$at + 1]), true);
        $text = json_encode($config['mcpServers']['stand']['args'] ?? null);
        $out(['type' => 'text_delta', 'text' => $text, 'data' => []]);
    } elseif ($text === 'model') {
        $text = ($option('--model') ?? '-') . ' ' . ($option('--effort') ?? '-');
        $out(['type' => 'text_delta', 'text' => $text, 'data' => []]);
    } elseif ($text === 'cwd') {
        $text = getcwd();
        $out(['type' => 'text_delta', 'text' => $text, 'data' => []]);
    } else {
        $images = array_map(basename(...), $input['images'] ?? []);
        $text = 'Echo: ' . $text . ($resume !== null ? " (resumed {$resume})" : '') . ($images !== [] ? ' [images: ' . implode(', ', $images) . ']' : '');
        $out(['type' => 'text_delta', 'text' => 'Echo: ', 'data' => []]);
        $out(['type' => 'text_delta', 'text' => substr($text, 6), 'data' => []]);
    }
    $out(['type' => 'completed', 'text' => '', 'data' => ['finish_reason' => 'stop']]);
    $out(['type' => 'result', 'text' => $text]);
    $out(['type' => 'idle']);
}
