<?php
/**
 * ProvidersController — the ProviderSearch screen.
 *
 * A searchable directory of hospitals / doctors / labs / ambulances / clinics /
 * pharmacies. Backs the provider auto-fill on expense lines and the offline
 * provider list in the C++ client.
 */

declare(strict_types=1);

namespace AACRS\Theme;

use AACRS\Theme\ApiClient;
use AACRS\Theme\View;

final class ProvidersController
{
    private ApiClient $api;
    private array $user;

    private const TYPES = ['hospital', 'doctor', 'lab', 'ambulance', 'clinic', 'pharmacy', 'other'];

    public function __construct(ApiClient $api, array $user)
    {
        $this->api  = $api;
        $this->user = $user;
    }

    private function canEdit(): bool
    {
        return in_array($this->user['role'] ?? '', ['admin', 'agent'], true);
    }

    public function index(): void
    {
        $q     = $_GET['q'] ?? '';
        $type  = $_GET['type'] ?? '';
        $query = array_filter(['q' => $q, 'type' => $type]);
        $qs    = $query ? '?' . http_build_query($query) : '';

        $data  = $this->api->unwrap($this->api->get('/providers' . $qs));
        $items = $data['items'] ?? [];

        $rows = '';
        foreach ($items as $p) {
            $rows .= '<tr>'
                . '<td>' . View::e($p['name']) . '</td>'
                . '<td><span class="tag tag-type">' . View::e($p['type']) . '</span></td>'
                . '<td>' . View::e(($p['country'] ?? '') . ($p['city'] ? ', ' . $p['city'] : '')) . '</td>'
                . '<td>' . View::e($p['practice_number'] ?: '—') . '</td>'
                . '<td>' . View::e($p['contact_name'] ?: '—') . ' ' . View::e($p['phone1'] ?? '') . '</td>'
                . '<td>' . View::e($p['gop_inpatient'] ?: '—') . '</td>'
                . '</tr>';
        }
        if (!$rows) {
            $rows = '<tr><td colspan="6" class="empty">No providers found.</td></tr>';
        }

        $typeOptions = '<option value="">All types</option>';
        foreach (self::TYPES as $t) {
            $typeOptions .= '<option value="' . $t . '" ' . ($type === $t ? 'selected' : '') . '>' . ucfirst($t) . '</option>';
        }

        $createForm = '';
        if ($this->canEdit()) {
            $ctypes = '';
            foreach (self::TYPES as $t) {
                $ctypes .= '<option value="' . $t . '">' . ucfirst($t) . '</option>';
            }
            $createForm = <<<HTML
<div class="card">
  <h3>Add provider</h3>
  <form id="add-provider-form" class="grid">
    <label>Name<input name="name" required></label>
    <label>Type<select name="type">{$ctypes}</select></label>
    <label>Country<input name="country"></label>
    <label>City<input name="city"></label>
    <label>Practice #<input name="practice_number"></label>
    <label>Contact name<input name="contact_name"></label>
    <label>Phone<input name="phone1"></label>
    <label>Email<input name="email" type="email"></label>
    <label>GOP (inpatient)<input name="gop_inpatient" placeholder="e.g. Accepts GOP"></label>
    <label>GOP (ER)<input name="gop_er" placeholder="e.g. Accepts GOP"></label>
    <div class="form-actions"><button class="btn btn-primary" type="submit">Add provider</button></div>
  </form>
</div>
HTML;
        }

        $qAttr   = View::e($q);
        $count   = count($items);
        $content = <<<HTML
<div class="page-head">
  <h1>Providers</h1>
  <div class="page-actions">
    <form class="inline-form" method="get" action="/app/providers">
      <input type="search" name="q" placeholder="Search name / contact / practice #…" value="{$qAttr}">
      <select name="type">{$typeOptions}</select>
      <button class="btn" type="submit">Search</button>
    </form>
  </div>
</div>
{$createForm}
<div class="card">
  <table class="table">
    <thead><tr><th>Name</th><th>Type</th><th>Location</th><th>Practice #</th><th>Contact</th><th>GOP</th></tr></thead>
    <tbody>{$rows}</tbody>
  </table>
  <div class="muted">{$count} provider(s)</div>
</div>
HTML;

        $sidebar = '<div class="side-section"><h4>Directory</h4><ul>'
            . '<li><a class="active" href="/app/providers">Providers</a></li>'
            . '</ul></div>'
            . '<div class="side-section"><h4>Cases</h4><ul>'
            . '<li><a href="/app/cases">Open Cases</a></li>'
            . '</ul></div>';

        echo View::layout([
            'title'   => 'Providers',
            'active'  => 'providers',
            'sidebar' => $sidebar,
            'content' => $content,
            'user'    => $this->user,
        ]);
    }
}
