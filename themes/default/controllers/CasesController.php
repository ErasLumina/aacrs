<?php
/**
 * CasesController — the case list, new-case form, and the case detail screen
 * (pinned status header + advisory-lock banner + sub-tabs).
 *
 * All data comes from the JSON API via ApiClient. The detail screen is the
 * heart of the app: a "case with sub-tabs" layout
 * (Summary | Clinical | Parties | Expenses | Notes) that shows the advisory
 * lock banner when another agent has the case open.
 */

declare(strict_types=1);

namespace AACRS\Theme;

use AACRS\Theme\ApiClient;
use AACRS\Theme\View;

final class CasesController
{
    private ApiClient $api;
    private array $user;

    public function __construct(ApiClient $api, array $user)
    {
        $this->api  = $api;
        $this->user = $user;
    }

    private function canEdit(): bool
    {
        return in_array($this->user['role'] ?? '', ['admin', 'agent'], true);
    }

    // --- Case list (Open Cases) ---
    public function index(): void
    {
        $status = $_GET['status'] ?? '';
        $q      = $_GET['q'] ?? '';
        $query  = array_filter([
            'status' => $status,
            'q'      => $q,
            'per_page' => 100,
        ]);
        $qs = $query ? '?' . http_build_query($query) : '';

        $data = $this->api->unwrap($this->api->get('/cases' . $qs));
        $items = $data['items'] ?? [];
        $total = $data['total'] ?? count($items);

        $rows = '';
        foreach ($items as $c) {
            $rows .= sprintf(
                '<tr data-case="%d">'
                . '<td><a class="case-link" href="/app/cases/%d">%s</a></td>'
                . '<td><span class="tag tag-%s">%s</span></td>'
                . '<td>%s</td>'
                . '<td>%s</td>'
                . '<td class="num">%s</td>'
                . '<td>%s</td>'
                . '</tr>',
                (int) $c['id'],
                (int) $c['id'],
                View::e($c['case_ref']),
                strtolower((string) ($c['status'] ?? 'IN_PROGRESS')),
                View::e($c['status'] ?? ''),
                View::e($c['case_type'] ?: '—'),
                View::e($c['incident_country'] ?: '—'),
                View::dt($c['date_opened'] ?? null),
                $c['expenses_incurred'] !== null ? number_format((float) $c['expenses_incurred'], 2) : '—'
            );
        }
        if (!$rows) {
            $rows = '<tr><td colspan="6" class="empty">No cases match. <a href="/app/cases/new">Create one</a>.</td></tr>';
        }

        // Pre-compute dynamic bits (heredocs can't do ' . expr . ' concatenation).
        $qAttr      = View::e($q);
        $selInProg  = $status === 'IN_PROGRESS' ? 'selected' : '';
        $selClosed  = $status === 'CLOSED' ? 'selected' : '';
        $newCaseBtn = $this->canEdit() ? '<a class="btn btn-primary" href="/app/cases/new">+ New Case</a>' : '';

        $content = <<<HTML
<div class="page-head">
  <h1>Open Cases</h1>
  <div class="page-actions">
    <form class="inline-form" method="get" action="/app/cases">
      <input type="search" name="q" placeholder="Search ref / notes…" value="{$qAttr}">
      <select name="status">
        <option value="">All statuses</option>
        <option value="IN_PROGRESS" {$selInProg}>In progress</option>
        <option value="CLOSED" {$selClosed}>Closed</option>
      </select>
      <button class="btn" type="submit">Filter</button>
    </form>
    {$newCaseBtn}
  </div>
</div>
<div class="card">
  <table class="table">
    <thead><tr>
      <th>Case</th><th>Status</th><th>Type</th><th>Country</th><th>Opened</th><th>Incurred</th>
    </tr></thead>
    <tbody>{$rows}</tbody>
  </table>
  <div class="muted">{$total} case(s)</div>
</div>
HTML;

        $sidebar = $this->sidebar('list');
        echo View::layout([
            'title'   => 'Open Cases',
            'active'  => 'cases',
            'sidebar' => $sidebar,
            'content' => $content,
            'user'    => $this->user,
        ]);
    }

    // --- New case form ---
    public function create(): void
    {
        if (!$this->canEdit()) {
            http_response_code(403);
            echo View::layout(['title' => 'Forbidden', 'active' => 'cases', 'sidebar' => $this->sidebar('new'),
                'content' => '<div class="alert alert-error">You do not have permission to create cases.</div>',
                'user' => $this->user]);
            return;
        }

        $today = date('Y-m-d');
        $clientOptions = '';
        try {
            foreach ($this->api->unwrap($this->api->get('/clients'))['items'] ?? [] as $cl) {
                $clientOptions .= '<option value="' . View::e($cl['name']) . '">' . View::e($cl['name'])
                    . (($cl['ref_number'] ?? '') !== '' ? ' (' . View::e($cl['ref_number']) . ')' : '') . '</option>';
            }
        } catch (\Throwable $e) {
            error_log('[aacrs] clients fetch failed: ' . $e->getMessage());
        }
        $content = <<<HTML
<div class="page-head"><h1>New Case</h1></div>
<form id="new-case-form" class="card form">
  <fieldset>
    <legend>Case meta</legend>
    <div class="grid">
      <label>Case type
        <input name="case_type" placeholder="e.g. Medical, Repatriation">
      </label>
      <label>Incident type
        <input name="incident_type" placeholder="e.g. Injury, Illness">
      </label>
      <label>Incident country
        <input name="incident_country" placeholder="e.g. South Africa">
      </label>
      <label>Date opened
        <input type="date" name="date_opened" value="{$today}">
      </label>
      <label>Incident date
        <input type="datetime-local" name="incident_date">
      </label>
      <label>Estimated cost
        <input type="number" step="0.01" name="estimated_cost">
      </label>
    </div>
    <label>Initial notes
      <textarea name="notes_initial" rows="3" placeholder="Summary of the initial request…"></textarea>
    </label>
  </fieldset>

  <fieldset>
    <legend>Parties</legend>
    <div class="grid">
      <label>Client company
        <select name="parties[client_company][name]" id="client-company-select">
          <option value="">— select client —</option>
          {$clientOptions}
        </select>
      </label>
      <label>Client ref #
        <input name="parties[client_company][ref_number]">
      </label>
      <label>Member / patient
        <input name="parties[member][name]" placeholder="Full name">
      </label>
      <label>Member ID #
        <input name="parties[member][id_number]">
      </label>
      <label>Member contact
        <input name="parties[member][contact_number]">
      </label>
      <label>Insurance company
        <input name="parties[insurance][name]" placeholder="Scheme / insurer">
      </label>
      <label>Insurance #
        <input name="parties[insurance][ref_number]">
      </label>
    </div>
  </fieldset>

  <div class="form-actions">
    <a class="btn" href="/app/cases">Cancel</a>
    <button class="btn btn-primary" type="submit">Add New Case</button>
  </div>
</form>
HTML;

        $sidebar = $this->sidebar('new');
        echo View::layout([
            'title'   => 'New Case',
            'active'  => 'cases',
            'sidebar' => $sidebar,
            'content' => $content,
            'user'    => $this->user,
        ]);
    }

    // --- Case detail (sub-tabs + advisory lock banner) ---
    public function show(int $id): void
    {
        $case = $this->api->unwrap($this->api->get('/cases/' . $id));
        $tab  = $_GET['tab'] ?? 'summary';
        $allowedTabs = ['summary', 'clinical', 'parties', 'expenses', 'notes'];
        if (!in_array($tab, $allowedTabs, true)) {
            $tab = 'summary';
        }

        // --- Advisory lock banner ---
        $holder     = $case['case_holder'] ?? null;
        $heldSince  = $case['held_since'] ?? null;
        $isMine     = $holder === ($this->user['username'] ?? null);
        $lockBanner = '';
        if ($holder) {
            if ($isMine) {
                $lockBanner = '<div class="lock-banner lock-mine">🔒 You are working on this case. '
                    . '<button class="btn btn-sm" data-action="release" data-case="' . $id . '">Release</button></div>';
            } else {
                $canForce = ($this->user['role'] ?? '') === 'admin';
                $lockBanner = '<div class="lock-banner lock-other">🔒 <strong>' . View::e($holder)
                    . '</strong> is working on this case (since ' . View::dt($heldSince) . ').'
                    . ($canForce ? ' <button class="btn btn-sm btn-warn" data-action="force-hold" data-case="' . $id . '">Take over</button>' : '')
                    . '</div>';
            }
        } elseif ($this->canEdit()) {
            $lockBanner = '<div class="lock-banner lock-free">This case is not held. '
                . '<button class="btn btn-sm" data-action="hold" data-case="' . $id . '">Take this case</button></div>';
        }

        // --- Pinned status header ---
        $status = $case['status'] ?? 'IN_PROGRESS';
        $incurred = ($case['expenses_incurred'] !== null) ? number_format((float) $case['expenses_incurred'], 2) : '—';
        $statusHeader = '<div class="case-statusbar">'
            . '<div class="cs-item"><span class="cs-label">Case</span> <a class="cs-ref" href="/app/cases/' . $id . '">' . View::e($case['case_ref'] ?? '') . '</a></div>'
            . '<div class="cs-item"><span class="cs-label">Status</span> <span class="tag tag-' . strtolower($status) . '">' . View::e($status) . '</span></div>'
            . '<div class="cs-item"><span class="cs-label">Type</span> ' . View::e($case['case_type'] ?: '—') . '</div>'
            . '<div class="cs-item"><span class="cs-label">Country</span> ' . View::e($case['incident_country'] ?: '—') . '</div>'
            . '<div class="cs-item"><span class="cs-label">Incurred</span> ' . $incurred . '</div>'
            . '<div class="cs-item"><span class="cs-label">Updated</span> ' . View::dt($case['updated_at'] ?? null) . ' by ' . View::e($case['updated_by'] ?: '—') . '</div>'
            . '</div>';

        // --- Sub-tab nav ---
        $tabs = [
            'summary'  => 'Summary',
            'clinical' => 'Clinical',
            'parties'  => 'Parties',
            'expenses' => 'Expenses',
            'notes'    => 'Notes',
        ];
        $tabNav = '';
        foreach ($tabs as $key => $label) {
            $cls = $key === $tab ? 'subtab active' : 'subtab';
            $tabNav .= sprintf('<a class="%s" href="/app/cases/%d?tab=%s">%s</a>', $cls, $id, $key, View::e($label));
        }

        // --- Active tab body ---
        switch ($tab) {
            case 'clinical':  $body = $this->tabClinical($case);   break;
            case 'parties':   $body = $this->tabParties($case);     break;
            case 'expenses':  $body = $this->tabExpenses($case);    break;
            case 'notes':     $body = $this->tabNotes($case);       break;
            default:          $body = $this->tabSummary($case);
        }

        $content = $statusHeader . $lockBanner . '<nav class="subtabs">' . $tabNav . '</nav>' . $body;

        // Pass the full case JSON to the page so JS can act on it (rev, etc.).
        $content .= '<script>window.AACRS_CASE = ' . json_encode($case, JSON_UNESCAPED_SLASHES) . ';</script>';

        echo View::layout([
            'title'   => 'Case ' . ($case['case_ref'] ?? $id),
            'active'  => 'cases',
            'sidebar' => $this->sidebar('show', $id),
            'content' => $content,
            'user'    => $this->user,
        ]);
    }

    // --- Tab renderers ---

    private function tabSummary(array $c): string
    {
        $f = function (string $k) use ($c) {
            $v = $c[$k] ?? '';
            return $v === '' || $v === null ? '—' : View::e((string) $v);
        };
        $est = ($c['estimated_cost'] !== null) ? number_format((float) $c['estimated_cost'], 2) : '—';
        $inc = ($c['expenses_incurred'] !== null) ? number_format((float) $c['expenses_incurred'], 2) : '—';
        return '<div class="card"><div class="grid">'
            . '<div class="field"><span class="f-label">Case type</span>' . $f('case_type') . '</div>'
            . '<div class="field"><span class="f-label">Incident type</span>' . $f('incident_type') . '</div>'
            . '<div class="field"><span class="f-label">Incident country</span>' . $f('incident_country') . '</div>'
            . '<div class="field"><span class="f-label">Date opened</span>' . $f('date_opened') . '</div>'
            . '<div class="field"><span class="f-label">Incident date</span>' . $f('incident_date') . '</div>'
            . '<div class="field"><span class="f-label">Estimated cost</span>' . $est . '</div>'
            . '<div class="field"><span class="f-label">Expenses incurred</span>' . $inc . '</div>'
            . '<div class="field"><span class="f-label">Created by</span>' . $f('created_by') . '</div>'
            . '<div class="field"><span class="f-label">Created at</span>' . View::dt($c['created_at'] ?? null) . '</div>'
            . '<div class="field"><span class="f-label">Rev</span>' . (int) ($c['rev'] ?? 0) . '</div>'
            . '</div>'
            . '<div class="field full"><span class="f-label">Initial notes</span><p class="pre">' . View::e($c['notes_initial'] ?? '') . '</p></div>'
            . '</div>';
    }

    private function tabClinical(array $c): string
    {
        $cl   = $c['clinical'] ?? [];
        $cid  = (int) $c['id'];
        $edit = $this->canEdit();

        // field key => [label, input type, textarea rows?]
        $fields = [
            ['diagnosis_initial',        'Diagnosis (initial)',        'text'],
            ['diagnosis_final',          'Diagnosis (final)',          'text'],
            ['surgery',                  'Surgery',                    'text'],
            ['icd10_codes',              'ICD-10 codes',               'text'],
            ['injury_date',              'Injury date',                'date'],
            ['injury_description',       'Injury description',         'text'],
            ['age',                      'Age',                        'number'],
            ['other_medical_conditions', 'Other conditions',           'text'],
            ['treatment_to_date',        'Treatment to date',          'text'],
            ['current_symptoms',         'Current symptoms',           'text'],
            ['referred_to',              'Referred to',                'text'],
            ['date_symptoms',            'Date of symptoms',           'date'],
            ['medical_history',          'Medical history',            'textarea'],
            ['previous_illnesses_surgery','Previous illnesses / surgery','textarea'],
            ['current_medications',      'Current medications',        'textarea'],
            ['existing_conditions',      'Existing conditions',        'textarea'],
            ['new_condition',            'New condition',              'textarea'],
            ['investigations_done',      'Investigations done',        'textarea'],
            ['initial_email_subject',    'Initial email subject',      'text'],
            ['notes_initial_request',    'Notes from initial request', 'textarea'],
        ];

        $val = function (string $k) use ($cl) {
            $v = $cl[$k] ?? '';
            return $v === null ? '' : (string) $v;
        };

        $rows = '';
        foreach ($fields as [$k, $label, $type]) {
            $v = View::e($val($k));
            if ($type === 'textarea') {
                $input = "<textarea name=\"{$k}\" rows=\"3\">{$v}</textarea>";
            } else {
                $input = "<input type=\"{$type}\" name=\"{$k}\" value=\"{$v}\">";
            }
            $rows .= "<label>" . View::e($label) . "{$input}</label>";
        }

        if ($edit) {
            return '<div class="card">'
                . '<h3>Clinical details</h3>'
                . '<form id="clinical-form" class="grid" data-case="' . $cid . '">'
                . $rows
                . '<div class="form-actions"><button class="btn btn-primary" type="submit">Save clinical</button></div>'
                . '</form></div>';
        }

        // Read-only view for non-editors.
        $f = function (string $k) use ($cl) {
            $v = $cl[$k] ?? '';
            return ($v === '' || $v === null) ? '—' : View::e((string) $v);
        };
        $html = '<div class="card"><div class="grid">';
        foreach ($fields as [$k, $label, $type]) {
            $html .= '<div class="field"><span class="f-label">' . View::e($label) . '</span>' . $f($k) . '</div>';
        }
        $html .= '</div></div>';
        return $html;
    }

    private function tabAuthorization(array $c): string
    {
        $a    = $c['authorization'] ?? [];
        $cid  = (int) $c['id'];
        $edit = $this->canEdit();

        $fields = [
            ['authorized',     'Authorized',       'bool'],
            ['auth_number',    'Authorization #',  'text'],
            ['date_admission', 'Date of admission','date'],
            ['hospital',       'Hospital',         'text'],
            ['date_surgery',   'Date of surgery',  'date'],
        ];

        $val = function (string $k) use ($a) {
            $v = $a[$k] ?? '';
            return $v === null ? '' : (string) $v;
        };

        if ($edit) {
            $rows = '';
            foreach ($fields as [$k, $label, $type]) {
                if ($type === 'bool') {
                    $checked = !empty($a[$k]) ? ' checked' : '';
                    $rows .= "<label class=\"check\"><input type=\"checkbox\" name=\"{$k}\" value=\"1\"{$checked}> " . View::e($label) . '</label>';
                } else {
                    $rows .= '<label>' . View::e($label) . "<input type=\"{$type}\" name=\"{$k}\" value=\"" . View::e($val($k)) . '"></label>';
                }
            }
            return '<div class="card">'
                . '<h3>Authorization (Section 3)</h3>'
                . '<form id="authorization-form" class="grid" data-case="' . $cid . '">'
                . $rows
                . '<div class="form-actions"><button class="btn btn-primary" type="submit">Save authorization</button></div>'
                . '</form></div>';
        }

        $f = function (string $k) use ($a) {
            $v = $a[$k] ?? '';
            if ($k === 'authorized') {
                return $v ? '<span class="tag tag-authorized">AUTHORIZED</span>' : '<span class="tag">Not yet</span>';
            }
            return ($v === '' || $v === null) ? '—' : View::e((string) $v);
        };
        $html = '<div class="card"><h3>Authorization (Section 3)</h3><div class="grid">';
        foreach ($fields as [$k, $label, $type]) {
            $html .= '<div class="field"><span class="f-label">' . View::e($label) . '</span>' . $f($k) . '</div>';
        }
        $html .= '</div></div>';
        return $html;
    }

    private function tabParties(array $c): string
    {
        $parties = $c['parties'] ?? [];
        $labels = [
            'client_company' => 'Client Company',
            'member'         => 'Member / Patient',
            'insurance'      => 'Insurance',
        ];
        $html = '<div class="card"><div class="grid">';
        foreach ($labels as $role => $label) {
            $p = null;
            foreach ($parties as $row) {
                if (($row['role'] ?? '') === $role) {
                    $p = $row;
                    break;
                }
            }
            $name    = $p['name'] ?? '';
            $ref     = $p['ref_number'] ?? '';
            $idnum   = $p['id_number'] ?? '';
            $contact = $p['contact_number'] ?? '';
            $html .= '<div class="party-block">'
                . '<h3>' . View::e($label) . '</h3>'
                . '<div class="field"><span class="f-label">Name</span>' . View::e($name ?: '—') . '</div>'
                . '<div class="field"><span class="f-label">Ref #</span>' . View::e($ref ?: '—') . '</div>'
                . '<div class="field"><span class="f-label">ID #</span>' . View::e($idnum ?: '—') . '</div>'
                . '<div class="field"><span class="f-label">Contact</span>' . View::e($contact ?: '—') . '</div>'
                . '</div>';
        }
        $html .= '</div></div>';
        return $html;
    }

    private function tabExpenses(array $c): string
    {
        $expenses = $c['expenses'] ?? [];
        $rows = '';
        foreach ($expenses as $e) {
            $rows .= '<tr data-expense="' . (int) $e['id'] . '">'
                . '<td>' . View::e($e['type_code']) . '</td>'
                . '<td>' . View::e($e['provider_name'] ?: '—') . '</td>'
                . '<td>' . View::e($e['practice_number'] ?: '—') . '</td>'
                . '<td class="num">' . ($e['amount'] !== null ? number_format((float) $e['amount'], 2) : '—') . '</td>'
                . '<td>' . ($e['invoiced'] ? 'Yes' : 'No') . '</td>'
                . '<td>' . View::e($e['invoice_number'] ?: '—') . '</td>'
                . ($this->canEdit() ? '<td><button class="btn btn-sm btn-danger" data-action="del-expense" data-case="' . ($c['id']) . '" data-expense="' . (int) $e['id'] . '">Delete</button></td>' : '')
                . '</tr>';
        }
        if (!$rows) {
            $rows = '<tr><td colspan="7" class="empty">No expenses yet.</td></tr>';
        }

        $addForm = '';
        if ($this->canEdit()) {
            $cid = (int) $c['id'];
            $opts = $this->expenseTypeOptions();
            $addForm = '<div class="card">'
                . '<h3>Add expense</h3>'
                . '<form id="add-expense-form" class="grid" data-case="' . $cid . '">'
                . '<label>Type<select name="type_code" id="expense-type">' . $opts . '</select></label>'
                . '<label>Provider (search><input name="provider_search" id="provider-search" placeholder="Search directory…" autocomplete="off"><div id="provider-results" class="provider-results"></div><input type="hidden" name="provider_id" id="provider-id"></label>'
                . '<label>Provider name<input name="provider_name" id="provider-name"></label>'
                . '<label>Practice #<input name="practice_number" id="practice-number"></label>'
                . '<label>Amount<input type="number" step="0.01" name="amount"></label>'
                . '<label>Invoice #<input name="invoice_number"></label>'
                . '<label>Invoiced<select name="invoiced"><option value="0">No</option><option value="1">Yes</option></select></label>'
                . '<div class="form-actions"><button class="btn btn-primary" type="submit">Add expense</button></div>'
                . '</form></div>';
        }

        return $addForm . '<div class="card"><table class="table"><thead><tr>'
            . '<th>Type</th><th>Provider</th><th>Practice #</th><th>Amount</th><th>Invoiced</th><th>Invoice #</th>'
            . ($this->canEdit() ? '<th></th>' : '')
            . '</tr></thead><tbody>' . $rows . '</tbody></table></div>';
    }

    private function tabNotes(array $c): string
    {
        $notes = $c['notes'] ?? [];
        $rows = '';
        foreach ($notes as $n) {
            $rows .= '<tr>'
                . '<td class="nowrap">' . View::dt($n['created_at'] ?? null) . '</td>'
                . '<td>' . View::e($n['author'] ?? '') . '</td>'
                . '<td><span class="tag tag-note">NOTE</span></td>'
                . '<td class="note-body">' . View::e($n['body'] ?? '') . '</td>'
                . '</tr>';
        }
        if (!$rows) {
            $rows = '<tr><td colspan="4" class="empty">No notes yet.</td></tr>';
        }

        $addBox = '';
        if ($this->canEdit()) {
            $cid = (int) $c['id'];
            // The textarea fills the card's space (taller, not a tiny 3-row box).
            $addBox = '<div class="card">'
                . '<h3>Add note</h3>'
                . '<form id="add-note-form" data-case="' . $cid . '">'
                . '<textarea name="body" class="note-composer" rows="8" placeholder="Append to the case timeline… (notes are permanent and cannot be deleted)"></textarea>'
                . '<div class="form-actions"><button class="btn btn-primary" type="submit">Add note</button></div>'
                . '</form></div>';
        }

        return $addBox . '<div class="card"><table class="table"><thead><tr>'
            . '<th>Date/Time</th><th>User</th><th>Type</th><th>Description</th>'
            . '</tr></thead><tbody>' . $rows . '</tbody></table></div>';
    }

    /** <option> list for the expense-type dropdown (from the API's seeded types). */
    private function expenseTypeOptions(): string
    {
        // Single source of truth: the cases module seeds expense_types and
        // exposes them via GET /expense-types — no hardcoded mirror here.
        $types = [];
        try {
            foreach ($this->api->unwrap($this->api->get('/expense-types'))['items'] ?? [] as $t) {
                $types[$t['code']] = $t['label'];
            }
        } catch (\Throwable $e) {
            error_log('[aacrs] expense-types fetch failed: ' . $e->getMessage());
        }
        $html = '';
        foreach ($types as $code => $label) {
            $html .= '<option value="' . View::e($code) . '">' . View::e($label) . '</option>';
        }
        return $html;
    }

    // --- Left sidebar (context actions) ---
    private function sidebar(string $mode, ?int $caseId = null): string
    {
        $html = '<div class="side-section"><h4>Cases</h4><ul>';
        $html .= '<li><a href="/app/cases">Open Cases</a></li>';
        if ($this->canEdit()) {
            $html .= '<li><a href="/app/cases/new">New Case</a></li>';
        }
        $html .= '</ul></div>';

        if ($mode === 'show' && $caseId) {
            $html .= '<div class="side-section"><h4>This case</h4><ul>'
                . '<li><a href="/app/cases/' . $caseId . '?tab=summary">Summary</a></li>'
                . '<li><a href="/app/cases/' . $caseId . '?tab=clinical">Clinical</a></li>'
                . '<li><a href="/app/cases/' . $caseId . '?tab=authorization">Authorization</a></li>'
                . '<li><a href="/app/cases/' . $caseId . '?tab=parties">Parties</a></li>'
                . '<li><a href="/app/cases/' . $caseId . '?tab=expenses">Expenses</a></li>'
                . '<li><a href="/app/cases/' . $caseId . '?tab=notes">Notes</a></li>'
                . '</ul></div>';
        }

        $html .= '<div class="side-section"><h4>Directory</h4><ul>'
            . '<li><a href="/app/providers">Providers</a></li>'
            . '</ul></div>';

        return $html;
    }
}
