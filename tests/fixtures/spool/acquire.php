<?php

declare(strict_types=1);

/**
 * A drain of FileSpoolTest's child processes: takes the spool at <directory>, prints whether it got it, and holds it
 * until it is killed.
 *
 * php acquire.php <directory>
 */

use n5s\WpObservability\Spool\FileSpool;

require \dirname(__DIR__, 3) . '/vendor/autoload.php';

$spool = new FileSpool($argv[1]);
$isAcquired = $spool->acquire();
echo $isAcquired ? "acquired\n" : "refused\n";
if ($isAcquired) {
    \sleep(30);
}
