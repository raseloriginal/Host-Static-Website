<?php
// Set the editor/dashboard login password in .env (CLI only).
// Usage:  php bin/set_password.php        (prompts; input is hidden)
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$env = dirname(__DIR__) . '/.env';
$hide = DIRECTORY_SEPARATOR === '/' && function_exists('posix_isatty') && posix_isatty(STDIN);
echo 'New password: ';
if ($hide) system('stty -echo');
$p1 = rtrim((string)fgets(STDIN), "\r\n");
echo "\nRepeat password: ";
$p2 = rtrim((string)fgets(STDIN), "\r\n");
if ($hide) system('stty echo');
echo "\n";
if ($p1 === '' || $p1 !== $p2) { fwrite(STDERR, "Passwords empty or do not match. Nothing changed.\n"); exit(1); }
if (strlen($p1) < 10) { fwrite(STDERR, "Use at least 10 characters. Nothing changed.\n"); exit(1); }

$lines = is_file($env) ? file($env, FILE_IGNORE_NEW_LINES) : [];
$lines = array_values(array_filter($lines, fn($l) => !str_starts_with($l, 'ADMIN_PASSWORD_HASH=')));
$lines[] = "ADMIN_PASSWORD_HASH='" . password_hash($p1, PASSWORD_BCRYPT) . "'";
file_put_contents($env, implode("\n", $lines) . "\n");
@chmod($env, 0640);
echo "Password saved to .env\n";
