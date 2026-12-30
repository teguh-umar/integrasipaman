<?php

/**
 * -------------------------------------------------------------------------
 * JumpServer Integration Dashboard plugin for GLPI
 * -------------------------------------------------------------------------
 * Admin users review (4.17.0): who integrasipaman treats as a JumpServer
 * admin, why, what should be questioned, and the reviewer's decision per
 * account (Access approved / To change / To remove, a comment required for
 * the last two). The export is the evidence for grcmanager's Periodic review
 * ticket. See inc/adminreview.class.php.
 *
 * Seeing the page needs the report right; recording a decision or changing
 * the page's settings needs the configuration right (UPDATE). Nothing here
 * calls JumpServer. The JumpServer user string and the comment are posted
 * hex-encoded, so the WAF never sees free text.
 * -------------------------------------------------------------------------
 */

include('../../../inc/includes.php');

Session::checkLoginUser();

include_once(__DIR__ . '/../inc/profile.class.php');
Session::checkRight(PluginIntegrasipamanProfile::RIGHT_REPORT, READ);

include_once(__DIR__ . '/../inc/adminreview.class.php');
include_once(__DIR__ . '/../inc/exporter.class.php');

$A        = 'PluginIntegrasipamanAdminReview';
$self     = Plugin::getWebDir('integrasipaman') . '/front/adminreview.php';
$now      = $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s');
$can_edit = Session::haveRight(PluginIntegrasipamanProfile::RIGHT_CONFIG, UPDATE);
$stored   = Config::getConfigurationValues(PluginIntegrasipamanConfig::CONFIG_CONTEXT);
$settings = $A::settings($stored);

$connections = $A::visibleConnections();
$cid         = (int) ($_POST['connection'] ?? $_GET['connection'] ?? 0);
if (!isset($connections[$cid])) {
    $cid = $connections === [] ? 0 : (int) array_key_first($connections);
}
$connection = $connections[$cid] ?? null;
$back       = $self . ($cid > 0 ? '?connection=' . $cid : '');

// --- POST: one decision ---------------------------------------------------------
if (isset($_POST['decide'])) {
    Session::checkRight(PluginIntegrasipamanProfile::RIGHT_CONFIG, UPDATE);
    $jms_user = $A::fromHex($_POST['jms_user__hex'] ?? null);
    $comment  = $A::fromHex($_POST['comment__hex'] ?? '');
    $decision = (string) ($_POST['decision'] ?? '');

    $error = '';
    if ($connection === null || $jms_user === null || $comment === null) {
        $error = __('The decision did not arrive intact. Reload the page and try again.', 'integrasipaman');
    } else {
        // Only an account that is on this connection's review now.
        $known = null;
        foreach ($A::build($A::load($connection, $now, $settings['period_days']), $settings, $now)['rows'] as $row) {
            if ($row['jms_user'] === $jms_user) {
                $known = $row;
                break;
            }
        }
        if ($known === null) {
            $error = __('This account is not on the review list any more.', 'integrasipaman');
        } elseif (!in_array($decision, $A::allowedDecisions($known), true)) {
            // 4.17.1: the same rule as the buttons, for a stale page or a hand-made POST.
            $error = __('This decision is not available for the account now. Reload the page.', 'integrasipaman');
        } else {
            $error = $A::decide($connection, $jms_user, $decision, $comment, (int) Session::getLoginUserID(), $now);
        }
    }
    Session::addMessageAfterRedirect(
        $error === '' ? __('Decision recorded.', 'integrasipaman') : $error,
        false,
        $error === '' ? INFO : ERROR
    );
    Html::redirect($back);
}

// --- POST: the page's settings (instance-wide) -----------------------------------
if (isset($_POST['save_settings'])) {
    if (!PluginIntegrasipamanConfig::canEditDefaults()) {
        Session::addMessageAfterRedirect(__('Changing these settings needs access to the root entity.', 'integrasipaman'), false, ERROR);
        Html::redirect($back);
    }
    $clean = $A::settings([
        $A::KEY_IDLE_DAYS   => (string) ($_POST['idle_days'] ?? ''),
        $A::KEY_PERIOD_DAYS => (string) ($_POST['period_days'] ?? ''),
        $A::KEY_ROLES       => mb_substr((string) ($_POST['roles'] ?? ''), 0, 500),
        $A::KEY_GROUPS      => mb_substr((string) ($_POST['admin_groups'] ?? ''), 0, 500),
    ]);
    Config::setConfigurationValues(PluginIntegrasipamanConfig::CONFIG_CONTEXT, [
        $A::KEY_IDLE_DAYS   => (string) $clean['idle_days'],
        $A::KEY_PERIOD_DAYS => (string) $clean['period_days'],
        $A::KEY_ROLES       => $A::tidyRoles((string) $clean['roles_text']),
        $A::KEY_GROUPS      => $A::tidyRoles((string) $clean['groups_text']),
    ]);
    Session::addMessageAfterRedirect(__('Configuration successfully updated.'));
    Html::redirect($back);
}

$only_flagged = ($_GET['only'] ?? '') === 'flagged';
$review       = $connection === null
    ? ['rows' => [], 'pull_fresh' => false, 'reviewed' => 0, 'total' => 0]
    : $A::build($data = $A::load($connection, $now, $settings['period_days']), $settings, $now);
$data       ??= ['pull_date' => '', 'last_command' => []];
$rows         = $only_flagged
    ? array_values(array_filter($review['rows'], static fn (array $r): bool => $r['flags'] !== []))
    : $review['rows'];

$flag_labels     = $A::flagLabels($settings['idle_days'], $settings['period_days']);
$note_labels     = $A::noteLabels();
$sharing_text    = static function (array $row): string {
    $s = $row['sharing'] ?? ['shared' => 0, 'joined' => 0, 'with' => []];
    if ($s['shared'] === 0 && $s['joined'] === 0) {
        return __('none', 'integrasipaman');
    }
    $text = sprintf(__('shared %1$d, joined %2$d', 'integrasipaman'), $s['shared'], $s['joined']);
    $with = array_slice($s['with'], 0, 5);
    return $text . ' - ' . sprintf(__('with %s', 'integrasipaman'), implode(', ', $with) . (count($s['with']) > 5 ? ', ...' : ''));
};
$source_labels   = $A::sourceLabels();
$decision_labels = $A::decisionLabels();

$why = static function (array $row) use ($source_labels): string {
    $text = $source_labels[$row['source']] ?? $row['source'];
    if ($row['groups'] !== []) {
        $text .= ': ' . implode(', ', $row['groups']);
    }
    if ($row['note'] !== '') {
        $text .= ' (' . $row['note'] . ')';
    }
    return $text;
};
$jms_text = static function (array $row): string {
    if ($row['jms_present'] === null) {
        return $row['jms_account'] === null ? __('Unknown', 'integrasipaman') : sprintf(__('Seen in an old pull: %s', 'integrasipaman'), $row['jms_role']);
    }
    if (!$row['jms_present']) {
        return __('Missing', 'integrasipaman');
    }
    $text = $row['jms_role'] !== '' ? $row['jms_role'] : __('Present', 'integrasipaman');
    if (($row['jms_admin_groups'] ?? []) !== []) {
        $text .= ' - ' . sprintf(__('admin group: %s', 'integrasipaman'), implode(', ', $row['jms_admin_groups']));
    }
    return $text;
};
$glpi_text = static function (array $row): string {
    return match ($row['glpi_status']) {
        'active'   => sprintf(__('%s (active)', 'integrasipaman'), $row['glpi_name']),
        'inactive' => sprintf(__('%s (inactive)', 'integrasipaman'), $row['glpi_name']),
        'deleted'  => sprintf(__('#%d (deleted)', 'integrasipaman'), $row['users_id']),
        default    => __('No GLPI user', 'integrasipaman'),
    };
};
$decision_text = static function (array $row) use ($decision_labels): string {
    $d = $row['decision'];
    if ($d === null) {
        return '';
    }
    return ($decision_labels[$d['decision']] ?? $d['decision']) . ' - ' . $d['date_creation']
        . ' - ' . ($d['reviewer'] ?? '') . ((string) ($d['comment'] ?? '') !== '' ? ': ' . $d['comment'] : '');
};

$last_command_pull = $data['last_command'] === [] ? '' : max($data['last_command']);
$meta = sprintf(
    __('Connection: %1$s - generated %2$s - last user pull %3$s - last command seen %4$s - no activity after %5$d days - review every %6$d days - JumpServer admin roles: %7$s - JumpServer admin groups: %10$s - reviewed %8$d of %9$d', 'integrasipaman'),
    $connection === null ? '-' : $connection->label(),
    $now,
    $data['pull_date'] !== '' ? $data['pull_date'] : '-',
    $last_command_pull !== '' ? $last_command_pull : '-',
    $settings['idle_days'],
    $settings['period_days'],
    $A::tidyRoles($settings['roles_text']),
    $review['reviewed'],
    $review['total'],
    $settings['groups_text'] !== '' ? $A::tidyRoles($settings['groups_text']) : '-'
);

// --- exports: before any HTML, from the very same rows the page shows --------------
$format = (string) ($_GET['format'] ?? '');
if ($format === 'csv' || $format === 'pdf') {
    $columns = [
        __('JumpServer user', 'integrasipaman'), __('Login', 'integrasipaman'), __('Why admin', 'integrasipaman'),
        __('GLPI user', 'integrasipaman'), __('JumpServer account', 'integrasipaman'),
        __('Last session', 'integrasipaman'), __('Last command', 'integrasipaman'),
        sprintf(__('High-risk commands lowered (%d days)', 'integrasipaman'), $A::LOWERED_DAYS),
        sprintf(__('Session sharing (%d days)', 'integrasipaman'), $settings['period_days']),
        __('Flags', 'integrasipaman'), __('Notes', 'integrasipaman'), __('Review due', 'integrasipaman'), __('Latest decision', 'integrasipaman'),
    ];
    $out = [];
    foreach ($rows as $row) {
        $out[] = [
            $row['jms_user'], $row['login'], $why($row), $glpi_text($row), $jms_text($row),
            $row['last_session'], $row['last_command'], $row['lowered'],
            $sharing_text($row),
            implode('; ', array_map(static fn (string $f): string => $flag_labels[$f] ?? $f, $row['flags'])),
            implode('; ', array_map(static fn (string $n): string => $note_labels[$n] ?? $n, $row['notes'])),
            $row['due'] ? __('Yes', 'integrasipaman') : __('No', 'integrasipaman'),
            $decision_text($row),
        ];
    }
    $stamp = date('Ymd_His', strtotime($now));
    if ($format === 'csv') {
        PluginIntegrasipamanExporter::sendCsv('JumpServer_admin_users_review_' . $cid . '_' . $stamp . '.csv', $columns, $out);
    } else {
        PluginIntegrasipamanExporter::sendPrintView(__('JumpServer admin users review', 'integrasipaman'), $meta, $columns, $out,
            __('No admin account.', 'integrasipaman'));
    }
    exit;
}

Html::header(
    __('Admin users review', 'integrasipaman'),
    '',
    \GlpiPlugin\Berkahsuite\Menu::SECTOR,
    'integrasipaman',
    'adminreview'
);
\GlpiPlugin\Berkahsuite\Menu::renderSubNav('integrasipaman', 'adminreview');

echo '<div class="card"><div class="card-body">';

if ($connection === null) {
    echo '<p>' . htmlescape(__('No JumpServer connection serves the entities you are working in.', 'integrasipaman')) . '</p>';
    echo '</div></div>';
    Html::footer();
    return;
}

// --- filters ------------------------------------------------------------------------
echo '<form method="get" action="' . htmlescape($self) . '" class="row g-2 align-items-end mb-3">';
if (count($connections) > 1) {
    echo '<div class="col-auto"><label class="form-label" for="ar-conn">' . htmlescape(__('Connection', 'integrasipaman')) . '</label>'
        . '<select class="form-select" id="ar-conn" name="connection">';
    foreach ($connections as $id => $c) {
        echo '<option value="' . (int) $id . '"' . ($id === $cid ? ' selected' : '') . '>' . htmlescape($c->label()) . '</option>';
    }
    echo '</select></div>';
} else {
    echo Html::hidden('connection', ['value' => $cid]);
}
echo '<div class="col-auto"><div class="form-check mb-2"><input class="form-check-input" type="checkbox" id="ar-only" name="only" value="flagged"'
    . ($only_flagged ? ' checked' : '') . '>'
    . '<label class="form-check-label" for="ar-only">' . htmlescape(__('Flagged only', 'integrasipaman')) . '</label></div></div>';
echo '<div class="col-auto"><button type="submit" class="btn btn-primary">' . htmlescape(__('Apply', 'integrasipaman')) . '</button></div>';
$export = ['connection' => $cid] + ($only_flagged ? ['only' => 'flagged'] : []);
echo '<div class="col-auto ms-auto">'
    . '<a class="btn btn-outline-secondary" href="' . htmlescape($self . '?' . http_build_query($export + ['format' => 'csv'])) . '">'
    . '<i class="ti ti-download me-1"></i>' . htmlescape(__('Export CSV', 'integrasipaman')) . '</a> '
    . '<a class="btn btn-outline-secondary" target="_blank" rel="noopener" href="' . htmlescape($self . '?' . http_build_query($export + ['format' => 'pdf'])) . '">'
    . '<i class="ti ti-printer me-1"></i>' . htmlescape(__('Export PDF', 'integrasipaman')) . '</a></div>';
echo '</form>';

// --- progress, like grcmanager's access review --------------------------------------
$pct = $review['total'] > 0 ? (int) round(100 * $review['reviewed'] / $review['total']) : 0;
echo '<p class="mb-1"><strong>' . htmlescape(sprintf(
    __('%1$d of %2$d admin account(s) reviewed in the last %3$d days', 'integrasipaman'),
    $review['reviewed'],
    $review['total'],
    $settings['period_days']
)) . '</strong></p>';
echo '<div class="progress mb-2" style="height: 6px"><div class="progress-bar" style="width: ' . $pct . '%"></div></div>';
echo '<p class="text-muted small">' . htmlescape($meta) . '</p>';
if (!$review['pull_fresh']) {
    echo '<div class="alert alert-warning">' . htmlescape(sprintf(
        __('The JumpServer user list is older than %d days or empty, so "Not in JumpServer" and the JumpServer role checks are off. Check the user pull cron.', 'integrasipaman'),
        $A::STALE_PULL_DAYS
    )) . '</div>';
}

// --- the rows -------------------------------------------------------------------------
echo '<div class="table-responsive"><table class="table table-sm table-hover card-table align-top"><thead><tr>';
foreach ([
    __('JumpServer user', 'integrasipaman'), __('Why admin', 'integrasipaman'), __('GLPI user', 'integrasipaman'),
    __('JumpServer account', 'integrasipaman'), __('Last activity', 'integrasipaman'),
    sprintf(__('Lowered (%d d)', 'integrasipaman'), $A::LOWERED_DAYS), __('Flags', 'integrasipaman'),
    __('Review', 'integrasipaman'),
] as $heading) {
    echo '<th>' . htmlescape($heading) . '</th>';
}
echo '</tr></thead><tbody>';
if ($rows === []) {
    echo '<tr><td colspan="8">' . htmlescape(__('No admin account.', 'integrasipaman')) . '</td></tr>';
}
foreach ($rows as $row) {
    // Every value here came from JumpServer, a setting or a person: htmlescape() on all of it.
    echo '<tr>';
    echo '<td>' . htmlescape($row['jms_user'])
        . ($row['login'] !== '' ? '<div class="text-muted small">' . htmlescape($row['login']) . '</div>' : '') . '</td>';
    echo '<td>' . htmlescape($why($row))
        . '<div class="text-muted small">' . htmlescape(sprintf(__('Session sharing (%d d): %s', 'integrasipaman'), $settings['period_days'], $sharing_text($row))) . '</div></td>';
    $glpi = htmlescape($glpi_text($row));
    if ($row['users_id'] > 0 && $row['glpi_status'] !== 'deleted') {
        $glpi = '<a href="' . htmlescape(User::getFormURLWithID($row['users_id'])) . '">' . $glpi . '</a>';
    }
    echo '<td>' . $glpi . '</td>';
    echo '<td>' . htmlescape($jms_text($row)) . '</td>';
    echo '<td>' . htmlescape($row['last_activity'] !== '' ? $row['last_activity'] : __('Never', 'integrasipaman')) . '</td>';
    echo '<td>' . (int) $row['lowered'] . '</td>';
    echo '<td>';
    foreach ($row['flags'] as $flag) {
        $tone = in_array($flag, [$A::FLAG_MANUAL, $A::FLAG_NOT_JMS_ADMIN, $A::FLAG_NO_SHARING], true) ? 'bg-yellow-lt' : 'bg-red-lt';
        echo '<span class="badge ' . $tone . ' me-1 mb-1">' . htmlescape($flag_labels[$flag] ?? $flag) . '</span>';
    }
    foreach ($row['notes'] as $note) {
        echo '<span class="badge bg-secondary-lt me-1 mb-1">' . htmlescape($note_labels[$note] ?? $note) . '</span>';
    }
    echo '</td>';

    echo '<td style="min-width: 22rem">';
    $d = $row['decision'];
    if ($d !== null) {
        $tone = match ($d['decision']) {
            $A::DECISION_APPROVED => 'bg-green-lt',
            $A::DECISION_CHANGE   => 'bg-yellow-lt',
            $A::DECISION_NEEDS_REVIEW => 'bg-orange-lt',
            default               => 'bg-red-lt',
        };
        echo '<div class="mb-1"><span class="badge ' . $tone . '">' . htmlescape($decision_labels[$d['decision']] ?? $d['decision']) . '</span> '
            . '<span class="text-muted small">' . htmlescape($d['date_creation'] . ' - ' . ($d['reviewer'] ?? '')) . '</span>'
            . ($row['due'] ? ' <span class="badge bg-orange-lt">' . htmlescape(__('Due again', 'integrasipaman')) . '</span>' : '')
            . ((string) ($d['comment'] ?? '') !== '' ? '<div class="small">' . htmlescape($d['comment']) . '</div>' : '')
            . '</div>';
    } else {
        echo '<div class="mb-1"><span class="badge bg-orange-lt">' . htmlescape(__('Not reviewed', 'integrasipaman')) . '</span></div>';
    }
    if ($can_edit) {
        echo '<form method="post" action="' . htmlescape($self) . '" class="adminreview-decide">';
        echo Html::hidden('connection', ['value' => $cid]);
        echo Html::hidden('jms_user__hex', ['value' => bin2hex($row['jms_user'])]);
        echo Html::hidden('decide', ['value' => 1]);
        $allowed = $A::allowedDecisions($row);
        $reopen  = $allowed === [$A::DECISION_NEEDS_REVIEW];
        echo '<textarea class="form-control form-control-sm mb-1" name="comment" rows="1" maxlength="' . $A::COMMENT_MAX . '"'
            . ' placeholder="' . htmlescape($reopen
                ? __('Why it needs review again (required)', 'integrasipaman')
                : __('Comment (required to change or remove)', 'integrasipaman')) . '"></textarea>';
        $buttons = [
            $A::DECISION_APPROVED     => ['btn-outline-success', $decision_labels[$A::DECISION_APPROVED]],
            $A::DECISION_CHANGE       => ['btn-outline-warning', $decision_labels[$A::DECISION_CHANGE]],
            $A::DECISION_REMOVE       => ['btn-outline-danger', $decision_labels[$A::DECISION_REMOVE]],
            $A::DECISION_NEEDS_REVIEW => ['btn-outline-secondary', __('Need review', 'integrasipaman')],
        ];
        foreach ($allowed as $value) {
            [$btn, $label] = $buttons[$value];
            echo '<button type="submit" name="decision" value="' . htmlescape($value) . '" class="btn btn-sm ' . $btn . ' me-1">'
                . htmlescape($label) . '</button>';
        }
        Html::closeForm();
    }
    echo '</td></tr>';
}
echo '</tbody></table></div>';

echo '<p class="text-muted small mt-3">' . htmlescape(__(
    'An admin here is rated MEDIUM instead of HIGH for a high-risk command on a production asset. Change the list where it lives: Setup > Risk Rules (fallback list), Setup > Correlation (admin groups), the User map page (manual rows), and JumpServer for the account. Attach the export to the grcmanager Periodic review ticket.',
    'integrasipaman'
)) . '</p>';

// --- settings ---------------------------------------------------------------------------
if (PluginIntegrasipamanConfig::canEditDefaults()) {
    echo '<details class="mt-3"><summary>' . htmlescape(__('Review settings (all connections)', 'integrasipaman')) . '</summary>';
    echo '<form method="post" action="' . htmlescape($self) . '" class="row g-2 align-items-end mt-2">';
    echo Html::hidden('connection', ['value' => $cid]);
    echo Html::hidden('save_settings', ['value' => 1]);
    echo '<div class="col-auto"><label class="form-label" for="ar-idle">' . htmlescape(__('No activity after (days)', 'integrasipaman')) . '</label>'
        . '<input type="number" min="1" max="3650" class="form-control" id="ar-idle" name="idle_days" value="' . (int) $settings['idle_days'] . '"></div>';
    echo '<div class="col-auto"><label class="form-label" for="ar-period">' . htmlescape(__('Review again after (days)', 'integrasipaman')) . '</label>'
        . '<input type="number" min="1" max="3650" class="form-control" id="ar-period" name="period_days" value="' . (int) $settings['period_days'] . '"></div>';
    echo '<div class="col-md-4"><label class="form-label" for="ar-roles">' . htmlescape(__('JumpServer admin roles (comma-separated)', 'integrasipaman')) . '</label>'
        . '<input type="text" maxlength="500" class="form-control" id="ar-roles" name="roles" value="' . htmlescape($A::tidyRoles($settings['roles_text'])) . '"></div>';
    echo '<div class="col-md-4"><label class="form-label" for="ar-groups">' . htmlescape(__('JumpServer admin user groups (comma-separated)', 'integrasipaman')) . '</label>'
        . '<input type="text" maxlength="500" class="form-control" id="ar-groups" name="admin_groups" value="' . htmlescape($A::tidyRoles($settings['groups_text'])) . '"></div>';
    echo '<div class="col-auto"><button type="submit" class="btn btn-primary">' . htmlescape(_sx('button', 'Save')) . '</button></div>';
    Html::closeForm();
    echo '</details>';
} else {
    // 4.17.0-rc5: the settings are instance-wide, so they are edited from the root
    // entity only. Say so, with the values in force, instead of hiding them silently.
    echo '<p class="text-muted small mt-3">' . htmlescape(sprintf(
        __('Review settings (all connections): no activity after %1$d days, review again after %2$d days, JumpServer admin roles: %3$s, JumpServer admin user groups: %4$s. They can be changed from the root entity, with the configuration update right.', 'integrasipaman'),
        $settings['idle_days'],
        $settings['period_days'],
        $settings['roles_text'] !== '' ? $A::tidyRoles($settings['roles_text']) : '-',
        $settings['groups_text'] !== '' ? $A::tidyRoles($settings['groups_text']) : '-'
    )) . '</p>';
}

echo '</div></div>';

// The comment is posted hex-encoded (comment__hex) and the textarea disabled for
// the submit, so free text never reaches the WAF. The server checks the rule
// again; this only saves a round trip.
$required = __('A comment is required for this decision.', 'integrasipaman');
echo Html::scriptBlock('(function () {
    document.querySelectorAll("form.adminreview-decide").forEach(function (form) {
        form.addEventListener("submit", function (ev) {
            var ta = form.querySelector("textarea[name=comment]");
            var decision = ev.submitter ? ev.submitter.value : "";
            if (decision !== "approved" && ta.value.trim() === "") {
                ev.preventDefault();
                alert(' . json_encode($required) . ');
                ta.focus();
                return;
            }
            form.querySelectorAll("input[data-hex-of]").forEach(function (h) { h.remove(); });
            var bytes = new TextEncoder().encode(ta.value), hex = "";
            for (var i = 0; i < bytes.length; i++) { hex += (bytes[i] < 16 ? "0" : "") + bytes[i].toString(16); }
            var h = document.createElement("input");
            h.type = "hidden"; h.name = "comment__hex"; h.value = hex; h.setAttribute("data-hex-of", "comment");
            form.appendChild(h);
            if (ev.submitter) {
                var d = document.createElement("input");
                d.type = "hidden"; d.name = "decision"; d.value = decision; d.setAttribute("data-hex-of", "decision");
                form.appendChild(d);
            }
            ta.disabled = true;
        });
    });
    window.addEventListener("pageshow", function () {
        document.querySelectorAll("form.adminreview-decide textarea[name=comment]").forEach(function (ta) { ta.disabled = false; });
    });
})();');

Html::footer();
