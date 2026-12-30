<?php
// Náhrada sendmailu pro api_test.php: zprávu jen připíše do souboru z prvního argumentu.
declare(strict_types=1);

file_put_contents($argv[1], stream_get_contents(STDIN) . "\n=====\n", FILE_APPEND);
