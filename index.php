<?php
/**
 * Front controller para Apache/Nginx e fallback do php -S sem router.
 * Reaproveita o roteador único para manter as mesmas URLs em qualquer servidor.
 */

require __DIR__ . '/router.php';
