<?php
// Standalone migration regression checks using temporary directories and a database double.
$root = sys_get_temp_dir() . '/erd-storage-' . uniqid();
mkdir($root);
define('ABSPATH', $root);
define('WP_CONTENT_DIR', $root . '/custom-content');
$GLOBALS['upload_base'] = $root . '/custom-uploads';
mkdir(WP_CONTENT_DIR);
mkdir(WP_CONTENT_DIR . '/erd-protected');
mkdir($GLOBALS['upload_base']);
$GLOBALS['random_counter'] = 0;

function trailingslashit($path) { return rtrim($path, '/\\') . '/'; }
function esc_sql($value) { return $value; }
function wp_mkdir_p($path) { return is_dir($path) || mkdir($path, 0777, true); }
function wp_upload_dir($time = null, $create_dir = true) { return array('basedir' => $GLOBALS['upload_base'], 'baseurl' => 'https://cdn.example.org/uploads', 'error' => false); }
function wp_generate_password($length = 12, $special_chars = true, $extra_special_chars = false) {
    $GLOBALS['random_counter']++;
    return str_repeat('x', $length - strlen((string)$GLOBALS['random_counter'])) . $GLOBALS['random_counter'];
}
function sanitize_file_name($filename) { return preg_replace('/[^A-Za-z0-9._-]/', '', $filename); }

class MigrationFixtureDB {
    public $rows = array();
    public $fail_update = false;
    public function get_results($query) { return array_map(function($row) { return (object)$row; }, $this->rows); }
    public function update($table, $data, $where, $formats = array(), $where_formats = array()) {
        if ($this->fail_update) { return false; }
        $updated = 0;
        foreach ($this->rows as &$row) {
            if ($row['protected_path'] === $where['protected_path']) {
                $row['protected_path'] = $data['protected_path'];
                $updated++;
            }
        }
        unset($row);
        return $updated;
    }
}
$wpdb = new MigrationFixtureDB();
require dirname(__DIR__) . '/includes/class-erd-activator.php';

function check_migration($condition, $label) {
    if (!$condition) { throw new Exception($label); }
    echo "PASS: $label\n";
}

$old_file = WP_CONTENT_DIR . '/erd-protected/shared.pdf';
file_put_contents($old_file, 'legacy private bytes');
$wpdb->rows = array(
    array('id' => 1, 'protected_path' => $old_file),
    array('id' => 2, 'protected_path' => $old_file),
);
$migration = new ReflectionMethod('ERDL_Activator', 'migrate_legacy_protected_files');
$migration->setAccessible(true);
check_migration(false !== ERDL_Activator::ensure_protected_directory(), 'Uploads protected directory is created from WordPress upload settings');
check_migration(false !== strpos(file_get_contents(ERDL_Activator::protected_dir() . '/.htaccess'), 'Require all denied'), 'Uploads storage receives a direct-access denial rule');
check_migration(true === $migration->invoke(null, 'fixture_files'), 'Referenced legacy files migrate successfully');
check_migration($wpdb->rows[0]['protected_path'] === $wpdb->rows[1]['protected_path'], 'Shared references receive the same migrated path');
check_migration(0 === strpos($wpdb->rows[0]['protected_path'], trailingslashit(realpath($GLOBALS['upload_base'])) . 'email-required-to-download/protected/'), 'Migration uses the custom uploads path');
check_migration('shared.pdf' !== basename($wpdb->rows[0]['protected_path']), 'Migrated filenames are replaced with unguessable names');
check_migration('legacy private bytes' === file_get_contents($wpdb->rows[0]['protected_path']), 'Migrated file contents are preserved');
check_migration(!file_exists($old_file) && !is_dir(WP_CONTENT_DIR . '/erd-protected'), 'Legacy copy and directory are removed only after migration');
$existing_migrated_file = $wpdb->rows[0]['protected_path'];
check_migration(false === ERDL_Activator::is_safe_protected_file('payload.php'), 'Executable PHP files are excluded from protected storage');
check_migration(false === ERDL_Activator::is_safe_protected_file('payload.zip'), 'Archives are excluded from protected storage');
check_migration(true === ERDL_Activator::is_safe_protected_file('document.pdf'), 'Ordinary document files remain eligible for protected storage');

$unsafe_dir  = WP_CONTENT_DIR . '/erd-protected';
$unsafe_file = $unsafe_dir . '/payload.zip';
mkdir($unsafe_dir);
file_put_contents($unsafe_file, 'archive bytes');
$wpdb->rows = array(array('id' => 9, 'protected_path' => $unsafe_file));
check_migration(false === $migration->invoke(null, 'fixture_files'), 'Archive migration is refused');
check_migration(file_exists($unsafe_file), 'Refused archive migration preserves the original file');
unlink($unsafe_file);
rmdir($unsafe_dir);

$retry_dir = WP_CONTENT_DIR . '/erd-protected';
mkdir($retry_dir);
$retry_file = $retry_dir . '/retry.pdf';
file_put_contents($retry_file, 'keep this copy');
$wpdb->rows = array(array('id' => 3, 'protected_path' => $retry_file));
$wpdb->fail_update = true;
check_migration(false === $migration->invoke(null, 'fixture_files'), 'Database failure stops the migration');
check_migration(file_exists($retry_file) && 'keep this copy' === file_get_contents($retry_file), 'Database failure preserves the original file');
$new_files = glob(trailingslashit($GLOBALS['upload_base']) . 'email-required-to-download/protected/*.pdf');
check_migration(1 === count($new_files) && $existing_migrated_file === realpath($new_files[0]), 'Database failure removes the unreferenced copied file');

foreach (glob(trailingslashit($GLOBALS['upload_base']) . 'email-required-to-download/protected/.*') as $file) { if (is_file($file) || is_link($file)) { unlink($file); } }
foreach (glob(trailingslashit($GLOBALS['upload_base']) . 'email-required-to-download/protected/*') as $file) { if (is_file($file) || is_link($file)) { unlink($file); } }
rmdir($GLOBALS['upload_base'] . '/email-required-to-download/protected');
rmdir($GLOBALS['upload_base'] . '/email-required-to-download');
unlink($retry_file);
foreach (glob(trailingslashit($retry_dir) . '.*') as $file) { if (is_file($file) || is_link($file)) { unlink($file); } }
rmdir($retry_dir);
rmdir($GLOBALS['upload_base']);
rmdir(WP_CONTENT_DIR);
rmdir($root);
