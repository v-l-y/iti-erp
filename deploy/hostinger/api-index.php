<?php
declare(strict_types=1);

// API front controller on shared hosting: the backend lives in ./internal (denied to the web).
require __DIR__ . '/internal/public/index.php';
