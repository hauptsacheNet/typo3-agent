<?php

declare(strict_types=1);

/**
 * Seed demo content for the README screenshots (readme-screenshots.spec.ts).
 * Run after Build/tests/e2e-seed.php on a fresh E2E instance:
 *
 *   php Build/tests/readme-screenshots-seed.php <path-to-sqlite.db>
 *
 * Build/run-e2e.sh runs it when README_SCREENSHOTS=1 is set.
 *
 * Creates a small page tree and three text elements on the root page, with
 * the fixed uids in README_CONTENT_UIDS: the fake LLM server's README
 * scenarios (fake-llm-server.php) write to exactly these content elements.
 */

const README_CONTENT_UIDS = [1, 2, 3];

$dbPath = $argv[1] ?? '';
if ($dbPath === '' || !is_file($dbPath)) {
    fwrite(STDERR, "Usage: php readme-screenshots-seed.php <path-to-sqlite.db>\n");
    exit(1);
}

$pdo = new PDO('sqlite:' . $dbPath);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

if ($pdo->query("SELECT uid FROM pages WHERE title = 'About us'")->fetchColumn() !== false) {
    echo "Demo content already present, nothing to do.\n";
    exit(0);
}

// All writes in one transaction: an interrupted run leaves nothing behind,
// so the "already present" check above never sees a half-seeded database.
$pdo->beginTransaction();

// `typo3 setup --create-site` adds a "Welcome" element on the root page;
// replace it with the demo content below.
$pdo->exec('DELETE FROM tt_content');

$now = time();
$insert = static function (string $table, array $row) use ($pdo): int {
    $columns = array_keys($row);
    $statement = $pdo->prepare(sprintf(
        'INSERT INTO %s (%s) VALUES (%s)',
        $table,
        implode(', ', $columns),
        implode(', ', array_fill(0, count($columns), '?')),
    ));
    $statement->execute(array_values($row));
    return (int)$pdo->lastInsertId();
};

$pdo->exec("UPDATE pages SET title = 'Home' WHERE uid = 1");
// Same workspace name as in the README's quick start.
$pdo->exec("UPDATE sys_workspace SET title = 'AI drafts' WHERE title = 'E2E Workspace'");

$pages = ['About us', 'Services', 'News', 'Contact'];
foreach ($pages as $index => $title) {
    $insert('pages', [
        'pid' => 1,
        'title' => $title,
        'slug' => '/' . strtolower(str_replace(' ', '-', $title)),
        'doktype' => 1,
        'sorting' => ($index + 1) * 256,
        'perms_userid' => 1,
        'perms_user' => 31,
        'perms_group' => 27,
        'perms_everybody' => 0,
        'tstamp' => $now,
        'crdate' => $now,
    ]);
}

$content = [
    [
        'header' => 'Sustainable packaging for your products',
        'bodytext' => '<p>For more than thirty years we have been developing packaging that protects your products on their way to the customer and at the same time conserves resources. Our team of engineers, designers and logistics experts looks at the whole journey of a product, from the production line to the shelf. We use recycled and recyclable materials wherever possible, and we keep testing new materials in our own laboratory so that you do not have to compromise between protection and sustainability.</p>',
    ],
    [
        'header' => 'Made to measure',
        'bodytext' => '<p>Every product is different, and so is every packaging we build. We start with a visit at your site, measure your products and your existing processes, and then design a packaging that fits exactly. Prototypes are ready within a week, and we adjust them together with you until everything is right. Small series and large volumes are both possible, and our machines can be integrated into your existing packaging lines.</p>',
    ],
    [
        'header' => 'Fast delivery across Europe',
        'bodytext' => '<p>Our three production sites in Germany, Poland and Spain allow us to deliver to almost every country in Europe within 48 hours. We plan stock together with you, so that you always have enough packaging available without having to store large quantities yourself. For urgent orders we offer an express service with delivery on the next working day.</p>',
    ],
];
foreach ($content as $index => $row) {
    $insert('tt_content', [
        'uid' => README_CONTENT_UIDS[$index],
        'pid' => 1,
        'CType' => 'text',
        'colPos' => 0,
        'header' => $row['header'],
        'bodytext' => $row['bodytext'],
        'sorting' => ($index + 1) * 256,
        'tstamp' => $now,
        'crdate' => $now,
    ]);
}

$insert('tx_agent_instruction', [
    'pid' => 1,
    'title' => 'Tone of voice',
    'mode' => 'always',
    'description' => '',
    'instruction' => '<p>Write in a friendly, factual tone. Address the reader as "you". Avoid superlatives and filler words.</p>',
    'tstamp' => $now,
    'crdate' => $now,
]);
$insert('tx_agent_instruction', [
    'pid' => 1,
    'title' => 'News articles',
    'mode' => 'on_demand',
    'description' => 'When writing or revising news records',
    'instruction' => '<p>Start with the most important fact. Keep the teaser under 200 characters.</p>',
    'tstamp' => $now,
    'crdate' => $now,
]);

$pdo->commit();

echo "Seeded demo pages, 3 content elements and 2 agent instructions.\n";
