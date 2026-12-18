<?php
/** Updater engine. Uses command-line unzip; repository credentials come from configuration. */
class FlinkisoUpdateRunner {
    const DEFAULT_URL = 'https://github.com/Techmentis/FlinkISO-QMS-Updates/archive/refs/heads/main.zip';
    private $root;
    private $config;
    private $emit;
    private $log;
    private $work;
    private $runErrors = array();

    public function __construct($root, $config = array(), $emit = null) {
        $this->root = rtrim($root, DIRECTORY_SEPARATOR);
        $this->log = $this->root . '/app/tmp/logs/updater.log';
        $this->config = $config ? $config : array();
        $this->emit = $emit;
    }

    public function repository() {
        $c = $this->config;
        if (!$c) {
            return array('url' => self::DEFAULT_URL, 'folder' => 'FlinkISO-QMS-Updates-main', 'pat' => '');
        }
        $missing = array();
        foreach (array('url', 'folder', 'pat') as $key) {
            if (!isset($c[$key]) || !is_string($c[$key]) || trim($c[$key]) === '') $missing[] = $key;
        }
        if ($missing) {
            throw new RuntimeException(__('Incomplete paid repository configuration. Missing or empty: ') . implode(', ', $missing) . '.');
        }
        $c['url'] = trim($c['url']);
        $c['folder'] = trim($c['folder']);
        $c['pat'] = trim($c['pat']);
        $this->validateUrl($c['url']);
        if (!preg_match('/^[A-Za-z0-9_-][A-Za-z0-9_.-]*$/D', $c['folder']) || strpos($c['folder'], '..') !== false || preg_match('/[\r\n]/', $c['pat'])) {
            throw new RuntimeException(__('Invalid repository folder or PAT configuration.'));
        }
        // GitHub browser archive URLs do not reliably accept PATs; use its API.
        if (preg_match('~^https://github.com/([^/]+)/([^/]+)/archive/(?:refs/heads/)?(.+)\.zip$~', $c['url'], $m)) {
            $c['url'] = 'https://api.github.com/repos/' . $m[1] . '/' . $m[2] . '/zipball/' . rawurlencode($m[3]);
            $c['apiArchive'] = true;
        }
        return $c;
    }

    public function latestCommit($repo = null) {
        if ($repo === null) $repo = $this->repository();
        if (!function_exists('curl_init')) return null;
        $url = $repo['url'];
        $browser = '~^https://github\.com/([^/]+)/([^/]+)/archive/(?:refs/heads/|refs/tags/)?(.+)\.zip$~';
        $api = '~^https://api\.github\.com/repos/([^/]+)/([^/]+)/zipball(?:/(.+))?$~';
        $codeload = '~^https://codeload\.github\.com/([^/]+)/([^/]+)/zip/(?:refs/heads/|refs/tags/)?(.+)$~';
        if (!preg_match($browser, $url, $parts) && !preg_match($api, $url, $parts)
            && !preg_match($codeload, $url, $parts)) return null;

        $apiBase = 'https://api.github.com/repos/' . rawurlencode($parts[1]) . '/' . rawurlencode($parts[2]);
        $headers = array('Accept: application/vnd.github+json');
        if (!empty($repo['pat'])) $headers[] = 'Authorization: Bearer ' . $repo['pat'];
        $commitUrl = $apiBase . '/commits' . (empty($parts[3]) ? '?per_page=1' : '/' . rawurlencode(rawurldecode($parts[3])));
        $handle = curl_init($commitUrl);
        curl_setopt_array($handle, array(
            CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 6,
            CURLOPT_USERAGENT => 'FlinkISO-Updater', CURLOPT_HTTPHEADER => $headers
        ));
        $body = curl_exec($handle);
        $status = curl_getinfo($handle, CURLINFO_HTTP_CODE);
        curl_close($handle);
        if ($status !== 200 || !is_string($body)) return null;
        $data = json_decode($body, true);
        if (empty($parts[3])) $data = isset($data[0]) ? $data[0] : null;
        if (empty($data['sha']) || !preg_match('/^[a-f0-9]{40}$/D', $data['sha'])
            || !isset($data['commit']['message']) || !is_string($data['commit']['message'])) return null;

        $author = isset($data['commit']['author']) ? $data['commit']['author'] : array();
        return array('sha' => $data['sha'], 'message' => $data['commit']['message'],
            'author' => isset($author['name']) ? $author['name'] : null,
            'date' => isset($author['date']) ? $author['date'] : null,
            'archive_url' => $apiBase . '/zipball/' . $data['sha']);
    }

    private function validateUrl($url) {
        $u = parse_url($url);
        if (!$u || empty($u['scheme']) || $u['scheme'] !== 'https' || empty($u['host']) ||
            !in_array(strtolower($u['host']), array('github.com', 'api.github.com', 'codeload.github.com'), true) ||
            isset($u['user']) || isset($u['pass']) || (isset($u['port']) && $u['port'] != 443)) {
            throw new RuntimeException(__('Update downloads and redirects must use HTTPS on GitHub.'));
        }
    }

    public function check() {
        $errors = array();
        foreach (array('/backup', '/backup/.updater') as $relative) {
            $path = $this->root . $relative;
            if ((file_exists($path) || is_link($path)) && !is_dir($path)) {
                $errors[] = 'Backup path is not a directory: ' . $path;
            }
            $this->writableErrors($path, $errors);
        }
        $this->failErrors($errors);
        $date = date('Y-m-d');
        $backup = $this->root . '/backup/' . $date;
        return array('date' => $date, 'reusable' => (bool)$this->findCompletedBackup($backup));
    }

    private function event($step, $percent, $message, $error = false, $warning = false, $display = true, $details = array()) {
        if (!empty($this->config['pat'])) $message = str_replace(trim($this->config['pat']), '[REDACTED]', $message);
        $row = array('step' => $step, 'percent' => $percent, 'message' => $message, 'error' => $error, 'warning' => $warning) + $details;
        if ($error || !empty($details['sql_error'])) $this->logError($step, $message);
        if ($display && $this->emit) call_user_func($this->emit, $row);
    }

    private function logError($step, $message) {
        if (!empty($this->config['pat'])) $message = str_replace(trim($this->config['pat']), '[REDACTED]', $message);
        $this->runErrors[] = array('step' => $step, 'message' => $message);
    }

    private function writeRunErrors($startedAt) {
        if (!$this->runErrors) return;
        $entry = json_encode(array('timestamp' => $startedAt, 'errors' => $this->runErrors),
            JSON_INVALID_UTF8_SUBSTITUTE);
        $this->runErrors = array();
        if (@file_put_contents($this->log, $entry . "\n", FILE_APPEND) === false) {
            error_log('FlinkISO updater could not write ' . $this->log . ' ' . $entry);
        }
    }

    private function mkdirChecked($path) {
        if (!is_dir($path) && !mkdir($path, 0700, true)) throw new RuntimeException(__('Cannot create directory: ') . $path);
    }

    private function writableErrors($path, &$errors) {
        while (!file_exists($path) && !is_link($path) && dirname($path) !== $path) {
            $path = dirname($path);
        }
        if (!is_writable($path) || (is_dir($path) && !is_executable($path))) {
            $errors[] = 'Cannot write: ' . $path;
        }
    }

    private function failErrors($errors) {
        if ($errors) throw new RuntimeException(implode("\n", array_unique($errors)));
    }

    /** Walk without following links; collect every inaccessible path before mutating live files. */
    private function inventory($dir, $prefix = '', $exclude = array(), &$errors = array()) {
        $files = array();
        if (!is_readable($dir) || !is_executable($dir)) { $errors[] = 'Cannot read/traverse: ' . $dir; return $files; }
        $entries = scandir($dir);
        if ($entries === false) { $errors[] = 'Cannot list: ' . $dir; return $files; }
        foreach ($entries as $name) {
            if ($name === '.' || $name === '..') continue;
            $rel = $prefix . $name;
            if (in_array($rel, $exclude, true)) continue;
            $path = $dir . '/' . $name;
            if (is_link($path)) {
                // Materialize normal file links in the backup. Broken links and
                // directory links contain no application file to copy, so skip them.
                $target = realpath($path);
                if ($target !== false && is_file($target) && is_readable($target)) $files[$rel] = $target;
                continue;
            }
            if (is_dir($path)) $files += $this->inventory($path, $rel . '/', $exclude, $errors);
            elseif (!is_file($path) || !is_readable($path)) $errors[] = 'Cannot read file: ' . $path;
            else $files[$rel] = $path;
        }
        return $files;
    }

    private function copyChecked($from, $to) {
        $this->mkdirChecked(dirname($to));
        if (!copy($from, $to)) throw new RuntimeException(__('Copy failed: ') . $from . ' -> ' . $to);
    }

    public function run($repeatBackup, $confirmedDate, $executeSql, $schemaObjectExists = null) {
        $scratch = null;
        $step = 'connect';
        $startedAt = date('c');
        $this->runErrors = array();
        $active = true;
        register_shutdown_function(function () use (&$step, &$active, $startedAt) {
            if (!$active) return;
            $error = error_get_last();
            if ($error && in_array($error['type'], array(E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR), true)) {
                $this->logError($step, $error['message'] . ' in ' . $error['file'] . ':' . $error['line']);
                $this->writeRunErrors($startedAt);
            }
        });
        try {
            $this->event($step, 0, 'Preparing the repository connection.', false, false, true,
                array('log_path' => $this->log));
            $repo = $this->repository();
            if (!extension_loaded('curl')) throw new RuntimeException(__('Missing required PHP extension: cURL (php-curl).'));
            if (!function_exists('exec')) throw new RuntimeException(__('PHP exec() is required to run command-line unzip.'));
            $unzipCheck = array(); $unzipCheckStatus = 0;
            exec('command -v unzip 2>/dev/null', $unzipCheck, $unzipCheckStatus);
            if ($unzipCheckStatus !== 0 || !$unzipCheck) throw new RuntimeException(__('Command-line unzip is required.'));
            $errors = array();
            $this->writableErrors($this->root . '/backup', $errors);
            $this->writableErrors($this->root . '/backup/.updater', $errors);
            $this->failErrors($errors);
            $this->mkdirChecked($this->root . '/backup');
            $this->mkdirChecked($this->root . '/backup/.updater');
            $this->work = $this->root . '/backup/.updater/' . date('Ymd-His') . '-' . bin2hex(openssl_random_pseudo_bytes(8));
            $this->mkdirChecked($this->work);
            $commit = $this->latestCommit($repo);
            if ($commit) {
                $repo['url'] = $commit['archive_url'];
                unset($commit['archive_url']);
                $this->event($step, 100, $commit['message'], false, false, true, array('commit' => $commit));
            } else {
                $this->event($step, 100, 'Commit message unavailable. Using the configured archive.');
            }

            $step = 'backup';
            $this->event($step, 0, 'Preparing application backup...');
            $today = date('Y-m-d');
            $backup = $this->root . '/backup/' . $today;
            $reuseBackup = !$repeatBackup && $confirmedDate === $today
                ? $this->findCompletedBackup($backup) : false;
            if ($reuseBackup) {
                $backup = $reuseBackup;
            } elseif (is_dir($backup)) {
                $backup .= '/' . basename($this->work);
            }
            if ($reuseBackup) {
                $this->event($step, 100, 'Reusing completed backup: ' . $backup);
            } else {
                $errors = array();
                $files = $this->inventory($this->root, '', array('backup', '.git', 'app/webroot/updates', 'app/tmp'), $errors);
                foreach ($files as $rel => $path) $this->writableErrors($backup . '/' . $rel, $errors);
                $this->failErrors($errors);
                $this->mkdirChecked($backup);
                $count = count($files); $i = 0;
                foreach ($files as $rel => $path) {
                    $this->copyChecked($path, $backup . '/' . $rel);
                    if (++$i % 100 === 0) $this->event($step, (int)($i * 99 / max(1, $count)), 'Backed up ' . $i . ' / ' . $count . ' files.');
                }
                if (file_put_contents($backup . '/.complete', date('c')) === false) throw new RuntimeException(__('Cannot record completed backup: ') . $backup);
                $this->event($step, 100, 'Backup complete: ' . $backup);
            }

            $step = 'download';
            // Keep downloads isolated from previous runs and outside webroot.
            $scratch = $this->work . '/download';
            $this->mkdirChecked($scratch);
            $archive = $scratch . '/update.zip';
            $this->download($repo, $archive);
            $this->event($step, 100, 'Latest archive downloaded.');

            $step = 'extract';
            $this->event($step, 0, 'Extracting update archive...');
            $stage = $scratch . '/stage';
            $this->extract($archive, $stage, $repo);
            $source = $stage . '/' . $repo['folder'] . '/app';
            if (!is_dir($source)) throw new RuntimeException(__('Archive does not contain the configured folder/app directory.'));
            $this->event($step, 100, 'Archive extracted.');

            $step = 'validate';
            $this->event($step, 0, 'Preparing update files...');
            $errors = array();
            $incoming = array();
            $skip = array('Controller/BillingController.php', 'Lib/FlinkisoUpdater.php', 'View/Billing/update.ctp', 'Lib/FlinkisoUpdateRunner.php', 'Model/FlinkisoUpdate.php',
                'Controller/FlinkisoUpdaterController.php',
                'View/FlinkisoUpdater/index.ctp', 'View/Elements/flinkiso_update_history.ctp',
                'webroot/css/flinkiso-updater.css', 'webroot/js/flinkiso-updater.js');
            foreach (array('Controller', 'Model', 'View', 'Lib', 'webroot/css', 'webroot/js') as $directory) {
                $path = $source . '/' . $directory;
                if (is_dir($path)) $incoming += $this->inventory($path, $directory . '/', $skip, $errors);
            }
            foreach ($incoming as $relative => $unused) {
                if (in_array(strtolower(basename($relative)), array('.htaccess', '.user.ini', 'web.config'), true)) {
                    unset($incoming[$relative]);
                }
            }
            $sqlRelative = 'webroot/updates/updates.sql';
            $sqlPath = $source . '/' . $sqlRelative;
            if (is_readable($sqlPath) && is_file($sqlPath)) $incoming[$sqlRelative] = $sqlPath;
            if (!$incoming) $errors[] = 'Archive contains no application update files.';
            $checkedDirectories = array();
            foreach ($incoming as $rel => $path) {
                $dest = $this->root . '/app/' . $rel;
                $parent = dirname($dest);
                while (!is_dir($parent) && strlen($parent) >= strlen($this->root . '/app')) $parent = dirname($parent);
                if (!isset($checkedDirectories[$parent])) {
                    $this->writableErrors($parent, $errors);
                    $checkedDirectories[$parent] = true;
                }
                if (is_dir($dest)) $errors[] = 'File/directory conflict: ' . $dest;
                if (file_exists($dest) || is_link($dest)) $this->writableErrors($dest, $errors);
            }
            $this->failErrors($errors);
            $statements = array();
            $sqlMissing = !isset($incoming[$sqlRelative]);
            foreach ($sqlMissing ? array() : self::splitSql(file_get_contents($sqlPath)) as $sql) {
                $statements = array_merge($statements, self::splitColumnAdditions($sql));
            }
            // Prepare all source files and rollback copies outside the application first.
            foreach ($incoming as $rel => $path) {
                $prepared = $this->work . '/new/' . $rel;
                $this->copyChecked($path, $prepared);
                if ($rel === 'View/Elements/top-menu.ctp') $this->updateLegacyMenuLink($prepared);
                if (is_file($this->root . '/app/' . $rel)) $this->copyChecked($this->root . '/app/' . $rel, $this->work . '/old/' . $rel);
            }
            if (file_put_contents($this->work . '/manifest.json', json_encode(array_keys($incoming))) === false) throw new RuntimeException(__('Cannot write recovery manifest.'));
            $this->event($step, 100, 'Update files prepared.');

            $step = 'sql';
            $this->event($step, 0, 'Applying SQL before publishing application files.');
            if ($sqlMissing) $this->event($step, 0, 'No updates.sql was included.', false, false, false);
            foreach ($statements as $index => $statement) {
                $percent = (int)(($index + 1) * 100 / count($statements));
                try {
                    if (call_user_func($executeSql, $statement) === false) throw new RuntimeException('Database rejected statement.');
                } catch (Throwable $e) {
                    $showSqlError = $this->isMissingSchemaChange($statement, $schemaObjectExists);
                    if ($this->isExistingSchemaError($e) && !$showSqlError) {
                        $this->event($step, $percent, 'SQL statement ' . ($index + 1) . ' skipped because the table, column, or index already exists.');
                        continue;
                    }
                    $this->event($step, $percent, 'SQL statement ' . ($index + 1) . ' failed and was skipped.'
                        . "\nStatement: " . $statement . "\nDatabase error: " . $e->getMessage(),
                        false, false, true, array('sql_error' => true,
                            'show_sql_error' => $showSqlError));
                    continue;
                }
                $this->event($step, $percent, 'SQL statement ' . ($index + 1) . ' / ' . count($statements) . ' processed.');
            }
            $this->event($step, 100, 'SQL processing completed.');
            $step = 'install';
            $this->event($step, 0, 'Publishing application files...');
            $this->publish($incoming);
            $this->event($step, 100, 'Application files installed.');
            $this->event('complete', 100, 'Application update installed. Backup: ' . $backup);
        } catch (Throwable $e) {
            $this->event($step, 0, $e->getMessage(), true);
        } finally {
            if ($scratch !== null) $this->discardDownload($scratch);
            $this->writeRunErrors($startedAt);
            $active = false;
        }
    }

    private function updateLegacyMenuLink($path) {
        $menu = file_get_contents($path);
        if ($menu === false) throw new RuntimeException(__('Cannot read the staged navigation menu.'));
        $legacy = "'controller'=>'billing','action'=>'update'";
        $updated = str_replace($legacy, "'controller'=>'flinkiso_updater','action'=>'index'", $menu);
        if ($updated === $menu) return;

        $legacyGuard = "if(\$this->Session->read('User.is_mr') == true){";
        $guard = "if (\$this->Session->read('User.is_mr') || \$this->Session->read('User.is_super_user')) {";
        $updated = str_replace($legacyGuard, $guard, $updated);
        if (file_put_contents($path, $updated) === false) {
            throw new RuntimeException(__('Cannot update the staged updater link.'));
        }
    }

    private function isExistingSchemaError($exception) {
        if (!$exception instanceof PDOException) return false;
        $info = $exception->errorInfo;
        if (isset($info[1])) return in_array((int)$info[1], array(1050, 1060, 1061), true);
        return in_array((string)$exception->getCode(), array('42S01', '42S21'), true);
    }

    /** Best-effort cleanup of this run only. Never follow extracted links. */
    private function discardDownload($path) {
        if (is_link($path) || is_file($path)) {
            @unlink($path);
            return;
        }
        if (!is_dir($path)) return;
        $entries = @scandir($path);
        if ($entries === false) return;
        foreach ($entries as $name) {
            if ($name !== '.' && $name !== '..') $this->discardDownload($path . '/' . $name);
        }
        @rmdir($path);
    }

    private function findCompletedBackup($directory) {
        if (is_file($directory . '/.complete')) return $directory;
        $matches = glob($directory . '/*/.complete');
        if (!$matches) return false;
        usort($matches, function ($a, $b) { return filemtime($b) - filemtime($a); });
        return dirname($matches[0]);
    }

    protected function download($repo, $path) {
        $url = $repo['url'];
        $attempt = 0;
        for ($redirect = 0; $redirect < 6; $redirect++) {
            $this->validateUrl($url);
            $location = null;
            $file = $path ? fopen($path, 'wb') : null;
            if ($path && !$file) throw new RuntimeException(__('Cannot write archive: ') . $path);
            $ch = curl_init($url);
            $headers = array('Accept: application/vnd.github+json');
            // Never forward the PAT to a signed codeload redirect.
            if (!empty($repo['pat']) && parse_url($url, PHP_URL_HOST) === 'api.github.com') $headers[] = 'Authorization: Bearer ' . $repo['pat'];
            curl_setopt_array($ch, array(CURLOPT_FOLLOWLOCATION => false, CURLOPT_CONNECTTIMEOUT => 30,
                CURLOPT_TIMEOUT => 900, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_USERAGENT => 'FlinkISO-Updater', CURLOPT_HTTPHEADER => $headers,
                CURLOPT_NOBODY => !$path, CURLOPT_RETURNTRANSFER => !$path,
                CURLOPT_HEADERFUNCTION => function ($handle, $line) use (&$location) {
                    if (stripos($line, 'Location:') === 0) $location = trim(substr($line, 9));
                    return strlen($line);
                }));
            if ($file) curl_setopt($ch, CURLOPT_FILE, $file);
            $ok = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); $errno = curl_errno($ch);
            curl_close($ch); if ($file) fclose($file);
            if ($ok === false) {
                if ($path && is_file($path)) @unlink($path);
                if (++$attempt < 4) { sleep($attempt); $redirect--; continue; }
                throw new RuntimeException(__('GitHub transfer failed after 4 attempts (cURL ') . $errno . '). Check network/TLS and disk write permissions.');
            }
            if ($code >= 300 && $code < 400 && $location) { $url = $location; $attempt = 0; continue; }
            if (($code === 429 || $code >= 500) && ++$attempt < 4) {
                if ($path && is_file($path)) @unlink($path);
                sleep($attempt);
                $redirect--;
                continue;
            }
            if ($code !== 200) throw new RuntimeException(__('GitHub returned HTTP ') . $code . '. Check repository URL and PAT access.');
            if ($path && filesize($path) === 0) throw new RuntimeException(__('GitHub returned an empty archive.'));
            return;
        }
        throw new RuntimeException(__('Too many GitHub redirects.'));
    }

    private function extract($archive, $stage, $repo) {
        // Validate original entry names before unzip can normalize traversal
        // paths, and before writing any extracted application files.
        $entries = array(); $listStatus = 0;
        exec('unzip -Z1 ' . escapeshellarg($archive) . ' 2>/dev/null', $entries, $listStatus);
        if($listStatus !== 0 || !$entries) throw new RuntimeException(__('Cannot read the update archive.'));
        foreach($entries as $entry) {
            if(!self::safeArchivePath($entry)) throw new RuntimeException(__('Unsafe path in update archive.'));
        }
        $this->mkdirChecked($stage);
        $output = array(); $status = 0;
        exec('unzip -oq ' . escapeshellarg($archive) . ' -d ' . escapeshellarg($stage) . ' 2>&1', $output, $status);
        if ($status !== 0) {
            $details = trim(implode("\n", array_slice($output, -20)));
            throw new RuntimeException(__('Could not unzip the update archive.') . ($details !== '' ? "\n" . $details : ''));
        }

        $expected = $stage . '/' . $repo['folder'];
        if (!is_dir($expected)) {
            $entries = array_values(array_filter(scandir($stage), function ($name) {
                return $name !== '.' && $name !== '..';
            }));
            if (count($entries) !== 1 || !is_dir($stage . '/' . $entries[0]) || !rename($stage . '/' . $entries[0], $expected)) {
                throw new RuntimeException(__('Cannot normalize GitHub archive folder.'));
            }
        }
    }

    private function resolveZipLink($name, $links, $names, $trail = array()) {
        if (isset($trail[$name])) return null;
        $trail[$name] = true;
        $parts = explode('/', dirname($name) . '/' . $links[$name]); $normal = array();
        foreach ($parts as $part) {
            if ($part === '' || $part === '.') continue;
            if ($part === '..') {
                if (!$normal) return null;
                array_pop($normal);
            } else $normal[] = $part;
        }
        $target = implode('/', $normal);
        if (!isset($names[$target]) || substr($target, -1) === '/') return null;
        return isset($links[$target]) ? $this->resolveZipLink($target, $links, $names, $trail) : $target;
    }

    public static function safeArchivePath($name) {
        return $name !== '' && !preg_match('~(^/|\\\\|:|[\x00-\x1f]|(?:^|/)\.{1,2}(?:/|$)|//)~', $name);
    }

    private function publish($incoming) {
        $written = array(); $dirs = array();
        try {
            foreach ($incoming as $rel => $unused) {
                $dest = $this->root . '/app/' . $rel;
                $dir = dirname($dest); $missing = array();
                while (!is_dir($dir)) { $missing[] = $dir; $dir = dirname($dir); }
                foreach (array_reverse($missing) as $dir) { if (!mkdir($dir, 0755)) throw new RuntimeException(__('Cannot create: ') . $dir); $dirs[] = $dir; }
                $ownedTemporary = false;
                $temporary = $dir . '/.flinkiso-new-' . basename($this->work);
                $ownedTemporary = true;
                $this->copyChecked($this->work . '/new/' . $rel, $temporary);
                $mode = is_file($dest) ? (fileperms($dest) & 0777) : 0644;
                if (!chmod($temporary, $mode) || !rename($temporary, $dest)) { unlink($temporary); throw new RuntimeException(__('Cannot publish: ') . $dest); }
                $ownedTemporary = false;
                $written[] = $rel;
                if (function_exists('opcache_invalidate')) opcache_invalidate($dest, true);
            }
        } catch (Throwable $e) {
            $errors = array($e->getMessage());
            if (!empty($ownedTemporary) && isset($temporary) && is_file($temporary)) {
                try { if (!unlink($temporary)) $errors[] = 'Cannot remove temporary file: ' . $temporary; }
                catch (Throwable $cleanupError) { $errors[] = $cleanupError->getMessage(); }
            }
            foreach (array_reverse($written) as $rel) {
                $dest = $this->root . '/app/' . $rel; $old = $this->work . '/old/' . $rel;
                try {
                    if (is_file($old)) {
                        if (!copy($old, $dest)) $errors[] = 'ROLLBACK FAILED: ' . $dest;
                    } elseif (!unlink($dest)) $errors[] = 'ROLLBACK FAILED: ' . $dest;
                } catch (Throwable $rollbackError) { $errors[] = 'ROLLBACK FAILED: ' . $dest . ': ' . $rollbackError->getMessage(); }
                if (function_exists('opcache_invalidate')) opcache_invalidate($dest, true);
            }
            foreach (array_reverse($dirs) as $dir) {
                try { if (!rmdir($dir)) $errors[] = 'Cannot remove new directory: ' . $dir; }
                catch (Throwable $rollbackError) { $errors[] = $rollbackError->getMessage(); }
            }
            throw new RuntimeException(implode("\n", $errors) . "\nFile rollback attempted. SQL has already run; review recovery log.");
        }
    }

    /** Split pure ADD-column lists so one existing column cannot hide other missing columns. */
    public static function splitColumnAdditions($sql) {
        $identifier = '(?:`(?:[^`]|``)+`|[A-Za-z_][A-Za-z0-9_$]*)';
        if (!preg_match('/^(ALTER\s+TABLE\s+' . $identifier . '(?:\s*\.\s*' . $identifier . ')?\s+)(.*)$/is', $sql, $match)) return array($sql);
        $parts = self::splitAlterClauses($match[2]);
        if (count($parts) < 2) return array($sql);
        foreach ($parts as $part) {
            if (!preg_match('/^ADD\s+(?:COLUMN\s+)?(?!(?:PRIMARY|UNIQUE|INDEX|KEY|CONSTRAINT|FOREIGN|CHECK|PARTITION)\b)' . $identifier . '\s+/i', $part)) return array($sql);
        }
        $out = array();
        foreach ($parts as $part) $out[] = $match[1] . $part;
        return $out;
    }

    private static function splitAlterClauses($body) {
        $parts = array(); $part = ''; $quote = null; $depth = 0; $n = strlen($body);
        for ($i = 0; $i < $n; $i++) {
            $c = $body[$i]; $next = $i + 1 < $n ? $body[$i + 1] : '';
            if ($quote !== null) {
                $part .= $c;
                if ($c === '\\' && $next !== '') { $part .= $next; $i++; }
                elseif ($c === $quote) {
                    if ($next === $quote) { $part .= $next; $i++; } else $quote = null;
                }
                continue;
            }
            if ($c === "'" || $c === '"' || $c === '`') $quote = $c;
            elseif ($c === '(') $depth++;
            elseif ($c === ')') $depth--;
            elseif ($c === ',' && $depth === 0) { $parts[] = trim($part); $part = ''; continue; }
            $part .= $c;
        }
        $parts[] = trim($part);
        return $parts;
    }

    private function isMissingSchemaChange($sql, $exists) {
        if (!$exists) return false;

        $identifier = '(?:`(?:[^`]|``)+`|[A-Za-z_][A-Za-z0-9_$]*)';
        $tableName = '(?:(?<schema>' . $identifier . ')\s*\.\s*)?(?<table>' . $identifier . ')';
        $decode = function ($name) {
            return $name[0] === '`' ? str_replace('``', '`', substr($name, 1, -1)) : $name;
        };

        try {
            if (preg_match('/^CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?' . $tableName . '(?=\s|\(|$)/i', $sql, $match)) {
                $schema = empty($match['schema']) ? null : $decode($match['schema']);
                return $exists($schema, $decode($match['table']), null) === false;
            }
            if (!preg_match('/^ALTER\s+TABLE\s+' . $tableName . '\s+(?<clauses>.+)$/is', $sql, $match)) {
                return false;
            }
            $schema = empty($match['schema']) ? null : $decode($match['schema']);
            $table = $decode($match['table']);
            foreach (self::splitAlterClauses($match['clauses']) as $clause) {
                if (preg_match('/^ADD\s+(?:COLUMN\s+)?(?:IF\s+NOT\s+EXISTS\s+)?'
                    . '(?!(?:PRIMARY|UNIQUE|INDEX|KEY|CONSTRAINT|FOREIGN|CHECK|PARTITION|FULLTEXT|SPATIAL)\b)'
                    . '(' . $identifier . ')(?=\s|$)/i', $clause, $column)
                    && $exists($schema, $table, $decode($column[1])) === false) {
                    return true;
                }
            }
        } catch (Throwable $e) {
            // Keep the original SQL failure in the log if its target cannot be verified.
        }
        return false;
    }

    /** SQL lexer: semicolons inside strings/comments do not terminate statements. */
    public static function splitSql($sql) {
        if (preg_match('/^\s*DELIMITER\b/im', $sql)) throw new RuntimeException(__('DELIMITER scripts are not supported. Supply ordinary SQL statements.'));
        $out = array(); $buffer = ''; $quote = null; $comment = null; $n = strlen($sql);
        for ($i = 0; $i < $n; $i++) {
            $c = $sql[$i]; $next = $i + 1 < $n ? $sql[$i + 1] : '';
            if ($comment === 'line') { if ($c === "\n") { $comment = null; $buffer .= "\n"; } continue; }
            if ($comment === 'block') { if ($c === '*' && $next === '/') { $comment = null; $i++; $buffer .= ' '; } continue; }
            if ($quote !== null) {
                $buffer .= $c;
                if ($c === '\\' && $next !== '') { $buffer .= $next; $i++; }
                elseif ($c === $quote) { if ($next === $quote) { $buffer .= $next; $i++; } else $quote = null; }
                continue;
            }
            if ($c === "'" || $c === '"' || $c === '`') { $quote = $c; $buffer .= $c; }
            elseif ($c === '#' || ($c === '-' && $next === '-' && ($i + 2 === $n || ctype_space($sql[$i + 2])))) $comment = 'line';
            elseif ($c === '/' && $next === '*') {
                if ($i + 2 < $n && $sql[$i + 2] === '!') throw new RuntimeException(__('Executable SQL comments are not supported.'));
                $comment = 'block'; $i++;
            } elseif ($c === ';') { if (trim($buffer) !== '') $out[] = trim($buffer); $buffer = ''; }
            else $buffer .= $c;
        }
        if ($quote !== null || $comment === 'block') throw new RuntimeException(__('Unterminated SQL quote or comment.'));
        if (trim($buffer) !== '') $out[] = trim($buffer);
        return $out;
    }
}
