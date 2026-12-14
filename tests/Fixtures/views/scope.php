<?php

declare(strict_types=1);

echo json_encode(['variables' => array_keys(get_defined_vars()), 'this' => isset($this)]);

$leaked = 'set by the view';
