<?php
App::uses('AppController', 'Controller');
App::uses('CakeText', 'Utility');
App::uses('FlinkisoUpdateRunner', 'Lib');

class FlinkisoUpdaterController extends AppController {
    public $uses = array('FlinkisoUpdate');

    public function beforeFilter() {
        // This instance-wide action is gated by the administrator role and a session token.
        if (!$this->Session->read('User.id')
            || ((int)$this->Session->read('User.is_mr') !== 1 && !$this->_is_super_user())) {
            throw new ForbiddenException(__('Only an authenticated administrator can run updates.'));
        }
        $this->_applyUserLanguage();
    }

    public function beforeRender() {
        // The updater also needs to render when generated application models are unavailable.
    }

    public function index() {
        $token = $this->Session->read('Updater.token');
        if (!$token) {
            $token = bin2hex(random_bytes(32));
            $this->Session->write('Updater.token', $token);
        }
        if ($this->request->is('get')) {
            $historyOnly = $this->request->query('history') === '1' && $this->request->is('ajax');
            unset($this->request->query['history']);

            $paginator = $this->Components->load('Paginator');
            $paginator->whitelist = array('page');
            $paginator->settings = array('paramType' => 'querystring', 'limit' => 20, 'recursive' => -1,
                'order' => array('started_at' => 'DESC', 'id' => 'DESC'));
            try {
                $history = $paginator->paginate($this->FlinkisoUpdate);
            } catch (NotFoundException $e) {
                unset($this->request->query['page']);
                $history = $paginator->paginate($this->FlinkisoUpdate);
            }
            $this->set(array('updaterToken' => $token, 'history' => $history));
            if ($historyOnly) {
                $this->autoLayout = false;
                $this->response->header('Cache-Control', 'no-store');
                return $this->render('/Elements/flinkiso_update_history');
            }
            return;
        }

        if (!$this->request->is('post')) throw new MethodNotAllowedException();
        $submitted = $this->request->data('token');
        if (!is_string($submitted) || !hash_equals($token, $submitted)) {
            return $this->_updaterJsonResponse(array('error' => __('Invalid updater token. Reload the page.')), 403);
        }

        $config = Configure::read('FlinkisoUpdater');
        $service = new FlinkisoUpdateRunner(ROOT, $config);
        $operation = $this->request->data('operation');
        if ($operation === 'check' || $operation === 'preview') {
            try {
                if ($operation === 'check') return $this->_updaterJsonResponse($service->check());
                if (session_id()) session_write_close();
                $commit = $service->latestCommit();
                if ($commit) unset($commit['archive_url']);
                $installed = $this->FlinkisoUpdate->find('first', array(
                    'recursive' => -1,
                    'conditions' => array('result' => array('completed', 'completed_with_errors')),
                    'fields' => array('commit_sha'),
                    'order' => array('finished_at' => 'DESC', 'started_at' => 'DESC', 'id' => 'DESC')
                ));
                $localSha = isset($installed['FlinkisoUpdate']['commit_sha']) ? $installed['FlinkisoUpdate']['commit_sha'] : null;
                return $this->_updaterJsonResponse(array('commit' => $commit, 'local_sha' => $localSha,
                    'update_available' => $commit && $localSha ? $commit['sha'] !== $localSha : null));
            } catch (Throwable $e) {
                return $this->_updaterJsonResponse(array('error' => $e->getMessage()), 500);
            }
        }
        if ($operation !== 'run') return $this->_updaterJsonResponse(array('error' => __('Unknown updater operation.')), 400);

        $db = $this->FlinkisoUpdate->getDataSource()->getConnection();
        if (!($db instanceof PDO)) return $this->_updaterJsonResponse(array('error' => __('Updater requires a PDO database connection.')), 500);
        $entry = array(
            'id' => CakeText::uuid(),
            'user_id' => $this->Session->read('User.id'),
            'user_name' => $this->Session->read('User.name') ?: $this->Session->read('User.id'),
            'started_at' => date('Y-m-d H:i:s'),
            'result' => 'running'
        );
        $table = $this->FlinkisoUpdate->getDataSource()->fullTableName($this->FlinkisoUpdate);
        $create = $db->prepare("INSERT INTO $table (id, user_id, user_name, started_at, result) VALUES (?, ?, ?, ?, ?)");
        if (!$create || !$create->execute(array_values($entry))) {
            return $this->_updaterJsonResponse(array('error' => __('Could not create an update history entry.')), 500);
        }

        $repeat = $this->request->data('repeat') === '1';
        $date = $this->request->data('date');
        ignore_user_abort(true);
        set_time_limit(0);
        if (session_id()) session_write_close();
        while (ob_get_level() > 0) ob_end_clean();
        header('Content-Type: application/x-ndjson; charset=utf-8');
        header('Cache-Control: no-store, no-transform');
        header('X-Accel-Buffering: no');
        $send = function ($row) {
            echo json_encode($row, JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
            flush();
        };

        $errors = array();
        $showSqlErrors = false;
        $result = 'failed';
        $final = null;
        $saved = false;
        $saveHistory = function () use ($db, $table, &$entry, &$result, &$errors, &$saved) {
            $finish = $db->prepare("UPDATE $table SET finished_at = ?, result = ?, error_log = ?,
                commit_sha = ?, commit_message = ?, commit_author = ?, commit_date = ?, log_path = ? WHERE id = ?");
            $saved = $finish && $finish->execute(array(date('Y-m-d H:i:s'), $result,
                $errors ? implode("\n\n", $errors) : null,
                $entry['commit_sha'] ?? null, $entry['commit_message'] ?? null,
                $entry['commit_author'] ?? null, $entry['commit_date'] ?? null,
                ($errors ? ($entry['log_path'] ?? null) : null), $entry['id']));
        };
        register_shutdown_function(function () use (&$saved, &$errors, $saveHistory) {
            if ($saved) return;
            $error = error_get_last();
            if (!$error || !in_array($error['type'], array(E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR), true)) return;
            $errors[] = __('PHP terminated during the update. See the server PHP error log.');
            try { $saveHistory(); }
            catch (Throwable $ignored) { CakeLog::write('error', 'Could not finalize interrupted updater history.'); }
        });
        $emit = function ($row) use (&$entry, &$errors, &$showSqlErrors, &$final, &$result, $send) {
            if (!empty($row['log_path'])) {
                $entry['log_path'] = $row['log_path'];
                unset($row['log_path']);
            }
            if (!empty($row['commit'])) {
                $entry['commit_sha'] = $row['commit']['sha'];
                $entry['commit_message'] = $row['commit']['message'];
                $entry['commit_author'] = $row['commit']['author'];
                $entry['commit_date'] = $row['commit']['date'];
            }
            if (!empty($row['error']) || !empty($row['sql_error'])) $errors[] = $row['message'];
            if (!empty($row['sql_error'])) {
                if (empty($row['show_sql_error'])) return;
                $showSqlErrors = true;
            }
            if ($row['step'] === 'complete') {
                $result = $errors ? 'completed_with_errors' : 'completed';
                $final = $row;
                return;
            }
            $send($row);
        };

        $send(array('step' => 'auth', 'percent' => 100, 'message' => __('Administrator session verified.')));
        set_error_handler(function ($severity, $message, $file, $line) {
            if (error_reporting() & $severity) throw new ErrorException($message, 0, $severity, $file, $line);
            return false;
        });
        try {
            $service = new FlinkisoUpdateRunner(ROOT, $config, $emit);
            $service->run($repeat, $date, function ($sql) use ($db) {
                $statement = $db->prepare($sql);
                if (!$statement || !$statement->execute()) {
                    $error = $statement ? $statement->errorInfo() : $db->errorInfo();
                    $exception = new PDOException(isset($error[2]) ? $error[2] : 'SQL execution failed.');
                    $exception->errorInfo = $error;
                    throw $exception;
                }
                $statement->closeCursor();
                return true;
            }, function ($schema, $table, $column) use ($db) {
                $conditions = 'TABLE_SCHEMA = COALESCE(?, DATABASE()) AND TABLE_NAME = ?';
                $parameters = array($schema, $table);
                if ($column === null) {
                    $source = 'information_schema.TABLES';
                } else {
                    $source = 'information_schema.COLUMNS';
                    $conditions .= ' AND COLUMN_NAME = ?';
                    $parameters[] = $column;
                }
                $query = $db->prepare("SELECT 1 FROM $source WHERE $conditions LIMIT 1");
                if (!$query || !$query->execute($parameters)) return null;
                $found = $query->fetchColumn() !== false;
                $query->closeCursor();
                return $found;
            });
        } catch (Throwable $e) {
            $errors[] = $this->_redact($e->getMessage(), $config);
        } finally {
            restore_error_handler();
        }
        try {
            $saveHistory();
        } catch (Throwable $e) {
            CakeLog::write('error', 'Could not finalize updater history ' . $entry['id'] . ' (' . $e->getCode() . ')');
        }
        $message = $final ? $final['message'] : ($errors ? end($errors) : __('Update failed.'));
        if ($result === 'completed_with_errors' && $showSqlErrors) {
            $message = __('Installation finished with SQL errors.') . "\n" . $message;
        }
        if (!$saved) $message .= "\n" . __('The update history could not be saved.');
        $send(array('step' => 'complete', 'percent' => 100, 'message' => $message,
            'result' => $result, 'show_sql_errors' => $showSqlErrors, 'error' => $result === 'failed',
            'log_path' => $errors ? ($entry['log_path'] ?? null) : null));
        exit;
    }

    private function _updaterJsonResponse($data, $status = 200) {
        $this->autoRender = false;
        $this->response->statusCode($status);
        $this->response->type('json');
        $this->response->header('Cache-Control', 'no-store');
        $this->response->body(json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE));
        return $this->response;
    }

    private function _redact($message, $config) {
        return !empty($config['pat']) ? str_replace(trim($config['pat']), '[REDACTED]', $message) : $message;
    }
}
