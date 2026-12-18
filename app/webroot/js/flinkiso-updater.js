(function () {
    'use strict';

    var root = document.getElementById('flinkiso-updater');
    if (!root) return;
    var stages = Array.prototype.slice.call(root.querySelectorAll('[data-stage]'));
    var detail = document.getElementById('updater-stage-detail');
    var heading = document.getElementById('updater-stage-heading');
    var status = document.getElementById('updater-status');
    var start = document.getElementById('updater-start');
    var history = document.getElementById('updater-history');
    var historyStatus = document.getElementById('updater-history-status');
    var historyRequest;
    var commit = document.getElementById('updater-commit');
    var availability = document.getElementById('updater-availability');
    var logPath = document.getElementById('updater-log-path');
    var verified = detail.textContent;
    var messages = [[verified], [], [], [], [], []];
    var stageFor = {auth: 0, connect: 1, backup: 2, download: 2, extract: 2, validate: 3, sql: 4, install: 4, complete: 5};
    var selected = 0;
    var latest = 0;
    var follow = true;

    function select(index) {
        selected = index;
        stages.forEach(function (button, i) { button.setAttribute('aria-pressed', String(i === index)); });
        heading.textContent = stages[index].querySelector('.updater-stage-title').textContent;
        detail.textContent = messages[index].join('\n');
        detail.scrollTop = follow ? detail.scrollHeight : 0;
    }

    stages.forEach(function (button, index) {
        button.addEventListener('click', function () {
            follow = index === latest;
            select(index);
        });
    });

    function request(operation, values) {
        var body = new URLSearchParams(values || {});
        body.set('operation', operation);
        body.set('token', root.dataset.token);
        return fetch(root.dataset.url, {method: 'POST', body: body});
    }

    function json(operation) {
        return request(operation).then(function (response) {
            return response.json().then(function (data) {
                if (!response.ok || data.error) throw new Error(data.error || 'The updater request failed.');
                return data;
            });
        });
    }

    function showCommit(item) {
        commit.textContent = item ? item.sha.slice(0, 10) + '  ' + item.message : 'Commit message unavailable.';
    }

    function showRow(row) {
        var stage = stageFor[row.step];
        if (stage === undefined) return;
        if (stage === 5) {
            logPath.querySelector('code').textContent = row.log_path || '';
            logPath.hidden = !row.log_path;
        }
        if (row.commit) showCommit(row.commit);
        if (messages[stage][messages[stage].length - 1] !== row.message) messages[stage].push(row.message);
        stages[stage].disabled = false;
        stages[stage].setAttribute('data-reached', '');
        latest = stage;
        if (follow || selected === stage) select(stage);
        status.textContent = stages[stage].querySelector('.updater-stage-title').textContent;
        if (stage === 5) {
            if (row.result === 'completed') {
                var success = document.createElement('strong');
                success.className = 'updater-success';
                success.textContent = 'Update completed successfully';
                status.textContent = '';
                status.append(success);
            } else if (row.error) {
                status.textContent = 'Update failed.';
            } else if (row.show_sql_errors) {
                status.textContent = 'Installation finished with SQL errors.';
            } else {
                status.textContent = 'Update completed. See the server log for details.';
            }
            follow = true;
            select(stage);
            var refresh = document.createElement('a');
            refresh.href = root.dataset.url;
            refresh.dataset.updaterHistoryLink = 'true';
            refresh.textContent = 'Refresh update history';
            status.append(' ', refresh);
        }
    }

    function run(check, repeat) {
        return request('run', {date: check.date, repeat: repeat ? '1' : '0'}).then(async function (response) {
            if (!response.ok) {
                var error = await response.json().catch(function () { return {}; });
                throw new Error(error.error || 'The updater could not start.');
            }
            var reader = response.body.getReader();
            var decoder = new TextDecoder();
            var pending = '';
            var finished = false;

            function consume(line) {
                if (!line.trim()) return;
                var row = JSON.parse(line);
                showRow(row);
                finished = finished || row.step === 'complete';
            }

            for (;;) {
                var chunk = await reader.read();
                pending += decoder.decode(chunk.value, {stream: !chunk.done});
                var lines = pending.split('\n');
                pending = lines.pop();
                lines.forEach(consume);
                if (chunk.done) break;
            }
            consume(pending);
            if (!finished) throw new Error('The connection ended before a result arrived. The update may still be running. Check the server log or reload the history.');
        });
    }

    root.addEventListener('click', function (event) {
        var link = event.target.closest('a[data-updater-history-link]');
        if (!link || event.defaultPrevented || event.button !== 0 || event.ctrlKey
            || event.metaKey || event.shiftKey || event.altKey) return;
        event.preventDefault();

        if (historyRequest) historyRequest.abort();
        var request = new AbortController();
        historyRequest = request;
        var url = new URL(link.href);
        url.searchParams.set('history', '1');
        history.setAttribute('aria-busy', 'true');
        historyStatus.textContent = 'Loading update history…';

        fetch(url, {headers: {'X-Requested-With': 'XMLHttpRequest'}, signal: request.signal})
            .then(function (response) {
                if (!response.ok || response.redirected) throw new Error('Could not load update history.');
                return response.text();
            }).then(function (html) {
                if (historyRequest !== request) return;
                var parsed = new DOMParser().parseFromString(html, 'text/html');
                var page = parsed.querySelector('[data-updater-history-page]');
                if (!page) throw new Error('Could not load update history.');
                history.replaceChildren(page);
                historyStatus.textContent = '';
                history.focus({preventScroll: true});
            }).catch(function () {
                if (historyRequest === request) historyStatus.textContent = 'Could not load update history. Try again.';
            }).finally(function () {
                if (historyRequest !== request) return;
                history.removeAttribute('aria-busy');
                historyRequest = null;
            });
    });

    function refreshAvailability() {
        return json('preview').then(function (data) {
            showCommit(data.commit);
            if (!data.commit) {
                availability.textContent = 'Could not compare the local and GitHub versions.';
            } else if (data.update_available === null) {
                availability.textContent = 'No installed GitHub commit has been recorded.';
            } else {
                availability.textContent = (data.update_available ? 'Update available.' : 'Up to date.')
                    + ' Installed commit ' + data.local_sha.slice(0, 10) + '.';
            }
            availability.className = data.update_available ? 'text-primary' : '';
        }).catch(function () {
            showCommit(null);
            availability.textContent = 'Could not compare the local and GitHub versions.';
            availability.className = '';
        });
    }

    refreshAvailability();
    start.addEventListener('click', function () {
        start.disabled = true;
        status.textContent = 'Checking today’s backup…';
        logPath.hidden = true;
        messages = [[verified], [], [], [], [], []];
        stages.forEach(function (button, index) {
            button.disabled = index !== 0;
            button.removeAttribute('data-reached');
        });
        follow = true;
        latest = 0;
        select(0);
        json('check').then(function (check) {
            var repeat = check.reusable && window.confirm(
                'A completed backup exists for ' + check.date + '. Select OK to create a timestamped backup or Cancel to reuse it.'
            );
            return run(check, repeat).then(refreshAvailability);
        }).catch(function (error) {
            status.textContent = error.message;
        }).finally(function () {
            start.disabled = false;
        });
    });
}());
