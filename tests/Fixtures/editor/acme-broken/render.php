<?php

declare(strict_types=1);

echo 'partial output';
ob_start();
echo 'nested output';

throw new RuntimeException('The view broke.');
