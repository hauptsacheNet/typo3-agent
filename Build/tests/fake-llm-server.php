<?php

declare(strict_types=1);

/**
 * Deterministic fake OpenAI-compatible LLM server for E2E tests.
 *
 * Run as router script for the PHP built-in server:
 *
 *   php -S 127.0.0.1:8089 Build/tests/fake-llm-server.php
 *
 * Point the agent extension at it via extension configuration:
 *
 *   EXTENSIONS.agent.apiUrl = http://127.0.0.1:8089/v1/
 *
 * The response is derived from the conversation state alone, so the server
 * is stateless and safe to reuse across tests:
 *
 *  - Last user message contains "E2E-TOOL" and no tool result followed it yet
 *    → emit a GetPage tool call (exercises the full tool-execution loop).
 *  - Last user message contains "E2E-TOOL" and a tool result is present
 *    → emit the final text "FAKE-LLM-TOOL-DONE ...".
 *  - Anything else → emit "FAKE-LLM-REPLY ..." echoing the user message.
 */

if (!str_ends_with(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?? '', '/chat/completions')) {
    http_response_code(404);
    header('Content-Type: application/json');
    echo json_encode(['error' => 'Only /chat/completions is implemented by the fake LLM server.']);
    return;
}

$request = json_decode(file_get_contents('php://input') ?: '', true);
if (!is_array($request)) {
    http_response_code(400);
    header('Content-Type: application/json');
    echo json_encode(['error' => 'Invalid JSON body.']);
    return;
}

$messages = is_array($request['messages'] ?? null) ? $request['messages'] : [];
$stream = (bool)($request['stream'] ?? false);
$model = (string)($request['model'] ?? 'fake-model');

// Locate the last user message and whether a tool result followed it.
$lastUserIndex = -1;
foreach ($messages as $index => $message) {
    if (($message['role'] ?? '') === 'user') {
        $lastUserIndex = $index;
    }
}
$userText = '';
if ($lastUserIndex >= 0) {
    $content = $messages[$lastUserIndex]['content'] ?? '';
    if (is_string($content)) {
        $userText = $content;
    } elseif (is_array($content)) {
        foreach ($content as $block) {
            if (is_array($block) && ($block['type'] ?? '') === 'text') {
                $userText .= (string)($block['text'] ?? '');
            }
        }
    }
}
$hasToolResultAfterUser = false;
foreach ($messages as $index => $message) {
    if ($index > $lastUserIndex && ($message['role'] ?? '') === 'tool') {
        $hasToolResultAfterUser = true;
        break;
    }
}

// Whether the E2E-WRITE scenario's WriteTable call already ran.
$e2eWriteDone = false;
foreach ($messages as $index => $message) {
    if ($index > $lastUserIndex && ($message['tool_call_id'] ?? '') === 'call_e2e_write') {
        $e2eWriteDone = true;
    }
}

// README screenshot scenarios (readme-screenshots.spec.ts) use natural
// prompts because they are visible in the screenshots. Count the scenario's
// own tool results after the prompt to know which step comes next.
$readmeStepsDone = 0;
foreach ($messages as $index => $message) {
    if ($index > $lastUserIndex
        && ($message['role'] ?? '') === 'tool'
        && str_starts_with((string)($message['tool_call_id'] ?? ''), 'call_readme_')) {
        $readmeStepsDone++;
    }
}
// tt_content uids seeded by readme-screenshots-seed.php → shortened bodytext.
$readmeShortTeasers = [
    1 => '<p>For more than thirty years we have been developing packaging that protects your products and conserves resources. We use recycled and recyclable materials wherever possible.</p>',
    2 => '<p>We measure your products and processes and design packaging that fits exactly. Prototypes are ready within a week, for small series and large volumes alike.</p>',
    3 => '<p>From our three production sites we deliver to almost every country in Europe within 48 hours. For urgent orders we deliver on the next working day.</p>',
];

// Decide on the assistant turn.
$toolCalls = null;
$text = null;
if (str_contains($userText, 'Shorten the teaser texts on this page') && $readmeStepsDone < count($readmeShortTeasers)) {
    $uid = $readmeStepsDone + 1;
    $toolCalls = [[
        'index' => 0,
        'id' => 'call_readme_' . $uid,
        'type' => 'function',
        'function' => [
            'name' => 'WriteTable',
            'arguments' => json_encode([
                'action' => 'update',
                'table' => 'tt_content',
                'uid' => $uid,
                'data' => ['bodytext' => $readmeShortTeasers[$uid]],
            ], JSON_UNESCAPED_SLASHES),
        ],
    ]];
    if ($readmeStepsDone === 0) {
        $text = 'I will shorten the three teaser texts on this page to two sentences each.';
    }
} elseif (str_contains($userText, 'Shorten the teaser texts on this page')) {
    $text = "I shortened the teaser texts of all three content elements to two sentences each:\n\n"
        . "- **Sustainable packaging for your products**: focus on experience and recycled materials\n"
        . "- **Made to measure**: custom design and fast prototypes\n"
        . "- **Fast delivery across Europe**: 48-hour delivery and express service\n\n"
        . 'The changes are in your workspace. Review them in the workspace preview and publish them when you are happy.';
} elseif (str_contains($userText, 'Create a text element from the attached flyer') && $readmeStepsDone === 0) {
    // Read the attachment the composer uploaded; its uid is in the marker block.
    preg_match('/sys_file:(\d+)/', $userText, $match);
    $text = 'I will read the flyer first.';
    $toolCalls = [[
        'index' => 0,
        'id' => 'call_readme_flyer_read',
        'type' => 'function',
        'function' => ['name' => 'ReadFile', 'arguments' => json_encode(['uid' => (int)($match[1] ?? 0)])],
    ]];
} elseif (str_contains($userText, 'Create a text element from the attached flyer') && $readmeStepsDone === 1) {
    $toolCalls = [[
        'index' => 0,
        'id' => 'call_readme_flyer_write',
        'type' => 'function',
        'function' => [
            'name' => 'WriteTable',
            'arguments' => json_encode([
                'action' => 'create',
                'table' => 'tt_content',
                'data' => [
                    'pid' => 1,
                    'CType' => 'text',
                    'colPos' => 0,
                    'header' => 'Open Day at our Hamburg plant',
                    'bodytext' => '<p><strong>Saturday, 12 June 2027, 10 am to 4 pm</strong></p>'
                        . '<p>See how our packaging is made: guided tours through production every hour, a materials lab for children and a talk on recycled fibre packaging at 2 pm.</p>'
                        . '<p>Free entry, no registration needed. Werkstrasse 12, 21079 Hamburg.</p>',
                ],
                'position' => 'bottom',
            ], JSON_UNESCAPED_SLASHES),
        ],
    ]];
} elseif (str_contains($userText, 'Create a text element from the attached flyer')) {
    $text = "I created the text element **Open Day at our Hamburg plant** at the end of the page. "
        . "It contains the date, the programme and the address from the flyer.\n\n"
        . 'The element is in your workspace. Check it in the workspace preview before you publish it.';
} elseif (str_contains($userText, 'Suggest three headlines for this page')) {
    $choice = [
        'question' => 'Which headline should I use for the home page?',
        'multiselect' => false,
        'options' => [
            ['label' => 'Packaging that protects your products and the planet', 'description' => 'Leads with the sustainability promise'],
            ['label' => 'Made to measure, delivered in 48 hours', 'description' => 'Leads with service and speed'],
            ['label' => 'Thirty years of sustainable packaging', 'description' => 'Leads with experience'],
        ],
    ];
    $text = "Here are three headline variants for the home page. Pick one and I will put it in place.\n\n```agent-choices\n"
        . json_encode($choice, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        . "\n```";
} elseif (str_contains($userText, 'E2E-TOOL') && !$hasToolResultAfterUser) {
    $toolCalls = [[
        'index' => 0,
        'id' => 'call_e2e_getpage',
        'type' => 'function',
        'function' => ['name' => 'GetPage', 'arguments' => '{"uid": 1}'],
    ]];
    $text = null;
} elseif (str_contains($userText, 'E2E-TOOL')) {
    $text = 'FAKE-LLM-TOOL-DONE: I inspected the page with the GetPage tool.';
} elseif (str_contains($userText, 'E2E-WRITE') && !$e2eWriteDone) {
    // Creates a content element in the task's workspace, so the chat has a
    // record in its "Workspace changes" drawer. Checks for its own tool
    // result: the page context the agent loads up front is a tool result too.
    $toolCalls = [[
        'index' => 0,
        'id' => 'call_e2e_write',
        'type' => 'function',
        'function' => [
            'name' => 'WriteTable',
            'arguments' => json_encode([
                'action' => 'create',
                'table' => 'tt_content',
                'data' => [
                    'pid' => 1,
                    'CType' => 'text',
                    'colPos' => 0,
                    'header' => 'E2E workspace change',
                ],
            ], JSON_UNESCAPED_SLASHES),
        ],
    ]];
    $text = null;
} elseif (str_contains($userText, 'E2E-WRITE')) {
    $text = 'FAKE-LLM-WRITE-DONE: I created a content element in your workspace.';
} elseif (str_contains($userText, 'E2E-IMAGE-CHOICE-URL')) {
    // Emit an agent-choices block whose image options carry direct `url` refs
    // (mixed with one sys_file uid) → exercises the URL pass-through in the
    // thumbnail grid. Must be checked before the plain E2E-IMAGE-CHOICE branch
    // since the trigger string contains it.
    $choice = [
        'question' => 'Welches Logo soll ich verwenden?',
        'multiselect' => str_contains($userText, 'E2E-IMAGE-CHOICE-URL-MULTI'),
        'options' => [
            ['label' => 'Logo blau', 'url' => '/fileadmin/e2e/logo-blau.png'],
            ['label' => 'Logo rot', 'url' => 'https://example.com/logo-rot.png'],
            ['label' => 'Team-Foto', 'uid' => 9992],
        ],
    ];
    $text = "FAKE-LLM-IMAGE-CHOICE-URL: bitte Logo auswählen.\n\n```agent-choices\n"
        . json_encode($choice, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        . "\n```";
} elseif (str_contains($userText, 'E2E-IMAGE-CHOICE')) {
    // Emit an agent-choices block with IMAGE options (each carrying a sys_file
    // uid) → the frontend renders clickable thumbnails. "…-MULTI" enables
    // multiselect. The picked labels+uids come back as a plain user message
    // and fall through to the default echo branch below.
    $choice = [
        'question' => 'Welche Bilder soll ich einbauen?',
        'multiselect' => str_contains($userText, 'E2E-IMAGE-CHOICE-MULTI'),
        'options' => [
            ['label' => 'Logo oben links', 'uid' => 9991],
            ['label' => 'Team-Foto', 'uid' => 9992],
        ],
    ];
    $text = "FAKE-LLM-IMAGE-CHOICE: bitte Bilder auswählen.\n\n```agent-choices\n"
        . json_encode($choice, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        . "\n```";
} elseif (str_contains($userText, 'E2E-CHOICE')) {
    // Emit an agent-choices block the chat frontend renders as a clickable card.
    // "E2E-CHOICE-MULTI" flips on multiselect. The clicked label(s) come back as
    // a plain user message and fall through to the default echo branch below.
    $choice = [
        'question' => 'Which title should I use?',
        'multiselect' => str_contains($userText, 'E2E-CHOICE-MULTI'),
        'options' => [
            ['label' => 'IT-News & Branchentrends', 'description' => 'best clarity + SEO'],
            ['label' => 'Enterprise IT & Technologie', 'description' => 'B2B-focused'],
            ['label' => 'Tech-Branche: News & Know-how', 'description' => 'content mix'],
        ],
    ];
    $text = "FAKE-LLM-CHOICE: please pick below.\n\n```agent-choices\n"
        . json_encode($choice, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        . "\n```";
} else {
    $text = 'FAKE-LLM-REPLY: Hello from the fake LLM. You said: ' . mb_substr($userText, 0, 200);
}
$finishReason = $toolCalls !== null ? 'tool_calls' : 'stop';

$id = 'chatcmpl-fake';
$created = 1700000000;

if (!$stream) {
    header('Content-Type: application/json');
    $assistantMessage = ['role' => 'assistant', 'content' => $text];
    if ($toolCalls !== null) {
        $assistantMessage['tool_calls'] = array_map(static function (array $tc): array {
            unset($tc['index']);
            return $tc;
        }, $toolCalls);
    }
    echo json_encode([
        'id' => $id,
        'object' => 'chat.completion',
        'created' => $created,
        'model' => $model,
        'choices' => [[
            'index' => 0,
            'message' => $assistantMessage,
            'finish_reason' => $finishReason,
        ]],
        'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2],
    ]);
    return;
}

header('Content-Type: text/event-stream; charset=utf-8');
header('Cache-Control: no-cache');

$emit = static function (array $delta, ?string $finish = null) use ($id, $created, $model): void {
    echo 'data: ' . json_encode([
        'id' => $id,
        'object' => 'chat.completion.chunk',
        'created' => $created,
        'model' => $model,
        'choices' => [[
            'index' => 0,
            'delta' => $delta,
            'finish_reason' => $finish,
        ]],
    ]) . "\n\n";
    flush();
};

$emit(['role' => 'assistant']);
if ($text !== null) {
    // Split the text into a few chunks so streaming rendering is exercised.
    foreach (mb_str_split($text, 24) as $chunk) {
        $emit(['content' => $chunk]);
    }
}
if ($toolCalls !== null) {
    // Split the tool call like real providers do: name first, then arguments.
    $emit(['tool_calls' => [[
        'index' => 0,
        'id' => $toolCalls[0]['id'],
        'type' => 'function',
        'function' => ['name' => $toolCalls[0]['function']['name'], 'arguments' => ''],
    ]]]);
    $emit(['tool_calls' => [[
        'index' => 0,
        'function' => ['arguments' => $toolCalls[0]['function']['arguments']],
    ]]]);
}
$emit([], $finishReason);
echo "data: [DONE]\n\n";
flush();
