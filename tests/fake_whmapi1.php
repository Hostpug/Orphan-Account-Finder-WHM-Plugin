<?php
// Stands in for whmapi1: answers from the JSON file named by GHO_FAKE_DB.
declare(strict_types=1);
$db = json_decode((string)file_get_contents((string)getenv('GHO_FAKE_DB')), true);
$fn = $argv[2] ?? '';
$ok = ($argv[1] ?? '') === '--output=json' && isset($db[$fn]);
echo json_encode(['metadata' => ['result' => $ok ? 1 : 0, 'reason' => $ok ? 'OK' : "no $fn"], 'data' => $db[$fn] ?? null]);
