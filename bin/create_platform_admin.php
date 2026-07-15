<?php

declare(strict_types=1);

/**
 * bin/create_platform_admin.php
 *
 * Creates a PLATFORM ADMINISTRATOR — you, the developer. This is the account that
 * signs into the platform area and creates SACCOs. It is not a SACCO user and belongs
 * to no tenant.
 *
 * WHY THIS SCRIPT HAD TO EXIST.
 * The only platform admin (dev@platform.test) lived in seed_data.sql — which also
 * carries the whole KPAS demo: fake members, fake loans, a fake ledger. You would never
 * load that into production. So a production deployment ran schema.sql alone and ended
 * up with ZERO platform admins and no way to create one.
 *
 * You could not sign in. You could not create a single SACCO. The system was
 * un-deployable, and the only way in would have been to hand-craft an Argon2id hash and
 * INSERT it with a SQL client.
 *
 * Run this once, on the server, after loading schema.sql:
 *
 *     php bin/create_platform_admin.php
 *
 * It refuses to run over the web (CLI only), never takes the password as an argument
 * (arguments are visible in `ps` and land in your shell history), and stores only the
 * Argon2id hash.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit("This script can only be run from the command line.\n");
}

require_once __DIR__ . '/../vendor/autoload.php';

use App\Core\Database;
use App\Core\PasswordHasher;
use App\Core\Uuid;

// The web bootstrap (includes/config.php) resolves a TENANT from the hostname and dies
// with "Invalid host" when there isn't one. There is no tenant here — that is the whole
// point — so the environment is loaded directly.
$dotenv = Dotenv\Dotenv::createImmutable(__DIR__ . '/..');
$dotenv->load();
$dotenv->required(['DB_HOST', 'DB_NAME', 'DB_USER', 'APP_KEY']);
date_default_timezone_set($_ENV['APP_TIMEZONE'] ?? 'UTC');

function prompt(string $question): string
{
    fwrite(STDOUT, $question);

    return trim((string) fgets(STDIN));
}

/**
 * Read a password without echoing it to the terminal. Someone standing behind you in a
 * Kampala office should not be able to read the platform password off the screen.
 */
function promptSecret(string $question): string
{
    fwrite(STDOUT, $question);

    // Only try to silence the terminal if STDIN really IS a terminal. When input is
    // piped, stty has nothing to talk to and floods stderr with "Inappropriate ioctl
    // for device".
    $isTty = function_exists('stream_isatty') && @stream_isatty(STDIN);

    if ($isTty && DIRECTORY_SEPARATOR !== '\\') {
        $original = trim((string) shell_exec('stty -g 2>/dev/null'));
        if ($original !== '') {
            shell_exec('stty -echo 2>/dev/null');
            $value = trim((string) fgets(STDIN));
            shell_exec('stty ' . escapeshellarg($original) . ' 2>/dev/null');
            fwrite(STDOUT, "\n");

            return $value;
        }
    }

    if ($isTty) {
        // A real terminal we cannot silence (Windows). Warn rather than quietly echo it.
        fwrite(STDOUT, "\n  [!] This terminal cannot hide input — the password WILL be visible as you type.\n  ");
    }

    return trim((string) fgets(STDIN));
}

fwrite(STDOUT, "\n");
fwrite(STDOUT, "  Create a platform administrator\n");
fwrite(STDOUT, "  ------------------------------\n");
fwrite(STDOUT, "  This account creates and manages SACCOs. It is not a SACCO user.\n\n");

$existing = (int) Database::raw("SELECT COUNT(*) AS c FROM platform_admins WHERE status = 'active'")->fetch()['c'];
if ($existing > 0) {
    fwrite(STDOUT, "  There " . ($existing === 1 ? 'is already 1 active platform administrator' : "are already {$existing} active platform administrators") . ".\n");
    if (strtolower(prompt('  Add another anyway? [y/N]: ')) !== 'y') {
        fwrite(STDOUT, "  Cancelled.\n\n");
        exit(0);
    }
    fwrite(STDOUT, "\n");
}

$email = strtolower(prompt('  Email:      '));
if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
    fwrite(STDERR, "  That is not a valid email address.\n\n");
    exit(1);
}

$clash = Database::raw('SELECT id FROM platform_admins WHERE email = :e', ['e' => $email])->fetch();
if ($clash !== false) {
    fwrite(STDERR, "  A platform administrator with that email already exists.\n\n");
    exit(1);
}

$fullName = prompt('  Full name:  ');
if ($fullName === '') {
    fwrite(STDERR, "  A name is required.\n\n");
    exit(1);
}

$password = promptSecret('  Password:   ');
$confirm = promptSecret('  Confirm:    ');

if ($password !== $confirm) {
    fwrite(STDERR, "\n  The passwords do not match.\n\n");
    exit(1);
}

// This one account can create SACCOs and impersonate their staff. It gets a stricter
// minimum than an ordinary user, because everything else in the platform depends on it.
if (mb_strlen($password) < 12) {
    fwrite(STDERR, "\n  Too short. A platform password must be at least 12 characters — this account can\n");
    fwrite(STDERR, "  create SACCOs and reach every one of them.\n\n");
    exit(1);
}

Database::raw(
    "INSERT INTO platform_admins (uuid, email, full_name, password_hash, status)
     VALUES (:uuid, :email, :name, :hash, 'active')",
    [
        'uuid' => Uuid::v4(),
        'email' => $email,
        'name' => $fullName,
        'hash' => PasswordHasher::hash($password),
    ]
);

fwrite(STDOUT, "\n");
fwrite(STDOUT, "  Created. Sign in at the platform host (the 'admin.' subdomain) as {$email}.\n");
fwrite(STDOUT, "\n");
fwrite(STDOUT, "  Before you go live:\n");
fwrite(STDOUT, "    - Delete the demo administrator:  DELETE FROM platform_admins WHERE email = 'dev@platform.test';\n");
fwrite(STDOUT, "    - Never load seed_data.sql into production — it carries the KPAS demo data.\n");
fwrite(STDOUT, "\n");
