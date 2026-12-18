<?php

declare(strict_types=1);

// The README, "Booting the engine", for a classic theme. The autoloader is the one of this repository: a real theme
// requires its own vendor/autoload.php.
require_once dirname(__DIR__, 5).'/vendor/autoload.php';

use Pollora\HexaBlock\Core\Blocks;

Blocks::boot();
