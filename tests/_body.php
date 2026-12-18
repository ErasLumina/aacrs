<?php
section('Core: health & routing');

[$st, $pl] = call($kernel, 'GET', '/health');
check('GET /health -> 200', $st === 200, "got $st");
check('health body has status ok', ($pl['status'] ?? '') === 'ok');

[$st, $pl] = call($kernel, 'GET', '/nope');
check('unknown route -> 404', $st === 404, "got $st");

[$st, $pl] = call($kernel, 'DELETE', '/health');
check('wrong method -> 405', $st === 405, "got $st");

section('Auth: login & guards');

[$st, $pl] = call($kernel, 'POST', '/cases', ['date_opened' => '2026-01-01']);
check('POST /cases without token -> 401', $st === 401, "got $st");

[$st, $pl] = call($kernel, 'POST', '/auth/login', ['username' => 'admin', 'password' => 'wrong']);
check('login with bad password -> 401', $st === 401, "got $st");

// The seeded admin uses the dev default password.
[$st, $pl] = call($kernel, 'POST', '/auth/login', ['username' => 'admin', 'password' => 'ChangeMe-Admin-1']);
check('login with valid creds -> 200', $st === 200, "got $st " . json_encode($pl));
$token = $pl['data']['token'] ?? null;
check('login returns a token', is_string($token) && strlen($token) === 64);
check('login returns role admin', ($pl['data']['user']['role'] ?? '') === 'admin');

[$st, $pl] = call($kernel, 'GET', '/auth/me', [], $token);
check('GET /auth/me with token -> 200', $st === 200, "got $st");
check('me returns username admin', ($pl['user']['username'] ?? '') === 'admin');

section('Cases: create & read');

[$st, $pl] = call($kernel, 'POST', '/cases', [
    'date_opened' => '2026-01-15',
    'case_type' => 'INTERNATIONAL',
    'incident_country' => 'Ghana',
    'estimated_cost' => 5000,
    'notes_initial' => 'MD request to arrange cover for cataract surgery.',
    'parties' => [
        'client_company' => ['name' => 'MD Medicus', 'ref_number' => 'CL-999'],
        'member' => ['name' => 'John Doe', 'id_number' => 'ID123', 'contact_number' => '+233555'],
        'insurance' => ['name' => 'Some Insurer', 'ref_number' => 'INS-42'],
    ],
    'clinical' => [
        'diagnosis_initial' => 'Cataract (OU)',
        'icd10_codes' => 'H25.9',
        'referred_to' => 'HOSPITAL',
    ],
], $token);
check('POST /cases -> 201', $st === 201, "got $st " . json_encode($pl));
$caseId = $pl['data']['id'] ?? null;
$caseRef = $pl['data']['case_ref'] ?? null;
check('case created with id', is_int($caseId) && $caseId > 0);
check('case_ref generated (generic format)', is_string($caseRef) && preg_match('/^CASE-\d{6}-\d{4}$/', $caseRef), "got $caseRef");

[$st, $pl] = call($kernel, 'GET', "/cases/$caseId", [], $token);
check('GET /cases/{id} -> 200', $st === 200, "got $st");
check('detail has 3 parties', count($pl['data']['parties'] ?? []) === 3, 'got ' . count($pl['data']['parties'] ?? []));
check('detail has clinical', isset($pl['data']['clinical']['diagnosis_initial']));
check('detail clinical diagnosis matches', ($pl['data']['clinical']['diagnosis_initial'] ?? '') === 'Cataract (OU)');
check('detail case_ref matches', ($pl['data']['case_ref'] ?? '') === $caseRef);

section('Cases: expenses');

[$st, $pl] = call($kernel, 'POST', "/cases/$caseId/expenses", [
    'type_code' => 'HOSPITAL_RECEIVING',
    'provider_name' => 'Accra Hospital',
    'amount' => 1200.50,
    'invoiced' => true,
], $token);
check('add expense -> 201', $st === 201, "got $st " . json_encode($pl));

[$st, $pl] = call($kernel, 'POST', "/cases/$caseId/expenses", [
    'type_code' => 'BOGUS_TYPE',
    'amount' => 10,
], $token);
check('add expense with bad type -> 422', $st === 422, "got $st");

[$st, $pl] = call($kernel, 'GET', "/cases/$caseId", [], $token);
check('expenses incurred recalculated', (float) ($pl['data']['expenses_incurred'] ?? 0) === 1200.50,
    'got ' . ($pl['data']['expenses_incurred'] ?? 'null'));

section('Notes: append-only timeline');

[$st, $pl] = call($kernel, 'POST', "/cases/$caseId/notes", ['body' => 'Patient admitted to ER.'], $token);
check('add note -> 201', $st === 201, "got $st");
$noteId = $pl['data']['id'] ?? null;

[$st, $pl] = call($kernel, 'POST', "/cases/$caseId/notes", ['body' => ''], $token);
check('add empty note -> 422', $st === 422, "got $st");

[$st, $pl] = call($kernel, 'GET', "/cases/$caseId/notes", [], $token);
check('list notes -> 1 item', count($pl['data']['items'] ?? []) === 1, 'got ' . count($pl['data']['items'] ?? []));
check('note author is admin', ($pl['data']['items'][0]['author'] ?? '') === 'admin');

section('Concurrency & sync (offline client path)');

$rev = (int) call($kernel, 'GET', "/cases/$caseId", [], $token)[1]['data']['rev'];

// Stale rev -> conflict.
[$st, $pl] = call($kernel, 'PATCH', "/cases/$caseId", ['status' => 'CLOSED', 'rev' => $rev - 1], $token);
check('PATCH with stale rev -> 409', $st === 409, "got $st");

// Correct rev -> success, rev bumps.
[$st, $pl] = call($kernel, 'PATCH', "/cases/$caseId", ['status' => 'CLOSED', 'rev' => $rev], $token);
check('PATCH with correct rev -> 200', $st === 200, "got $st");
check('rev incremented', ($pl['data']['rev'] ?? 0) === $rev + 1, 'got ' . ($pl['data']['rev'] ?? 'null'));

// Sync idempotency: pushing an older rev is a no-op.
[$st, $pl] = call($kernel, 'POST', "/cases/$caseId/sync", ['status' => 'IN_PROGRESS', 'rev' => $rev], $token);
check('sync with older rev -> applied=false', ($pl['data']['applied'] ?? null) === false, json_encode($pl));

// Sync with newer rev applies.
[$st, $pl] = call($kernel, 'POST', "/cases/$caseId/sync", ['status' => 'IN_PROGRESS', 'rev' => $rev + 5], $token);
check('sync with newer rev -> applied=true', ($pl['data']['applied'] ?? null) === true, json_encode($pl));

[$st, $pl] = call($kernel, 'GET', "/cases/$caseId", [], $token);
check('sync changed status back to IN_PROGRESS', ($pl['data']['status'] ?? '') === 'IN_PROGRESS');

section('Authorization: role enforcement');

// Create a viewer user (works against both the fake PDO and a real DB).
create_test_user('viewer1', 'Viewer-1', 'viewer');
[$st, $pl] = call($kernel, 'POST', '/auth/login', ['username' => 'viewer1', 'password' => 'Viewer-1']);
$viewerToken = $pl['data']['token'] ?? null;
check('viewer can log in', $st === 200, "got $st");

[$st, $pl] = call($kernel, 'POST', '/cases', ['date_opened' => '2026-01-01'], $viewerToken);
check('viewer cannot create case -> 403', $st === 403, "got $st");

[$st, $pl] = call($kernel, 'GET', '/cases', [], $viewerToken);
check('viewer can list cases -> 200', $st === 200, "got $st");

section('Notes are append-only (nothing can be deleted)');

// There is no DELETE /notes/{id} route at all — even an admin gets 404/405.
[$st, $pl] = call($kernel, 'DELETE', "/notes/$noteId", [], $token);
check('admin cannot delete note (no route) -> 404/405', in_array($st, [404, 405], true), "got $st");

// The note still exists after the (failed) delete attempt.
[$st, $pl] = call($kernel, 'GET', "/cases/$caseId/notes", [], $token);
check('note still present after delete attempt', ($pl['data']['items'][0]['id'] ?? 0) == $noteId, json_encode($pl['data'] ?? []));

section('List & filter');

[$st, $pl] = call($kernel, 'GET', '/cases?status=IN_PROGRESS', [], $token);
check('list filtered by status works', $st === 200 && isset($pl['data']['total']), json_encode($pl['data'] ?? []));

section('Providers: directory & search');

[$st, $pl] = call($kernel, 'POST', '/providers', [
    'name' => 'Example Central Hospital', 'type' => 'hospital',
    'country' => 'South Africa', 'province' => 'Gauteng', 'city' => 'Alberton',
    'practice_number' => '1234567', 'contact_name' => 'Taylor',
    'phone1' => '0115550000', 'email' => 'contact@example.com',
    'gop_inpatient' => 'Accepts GOP', 'gop_er' => 'Accepts GOP',
], $token);
check('create provider -> 201', $st === 201, "got $st " . json_encode($pl));
$provId = $pl['data']['id'] ?? null;
check('provider has id', is_int($provId) && $provId > 0);

[$st, $pl] = call($kernel, 'POST', '/providers', ['name' => 'X', 'type' => 'bogus'], $token);
check('create provider with bad type -> 422', $st === 422, "got $st");

[$st, $pl] = call($kernel, 'GET', '/providers?q=example', [], $token);
check('search providers by name finds it', ($pl['data']['items'][0]['name'] ?? '') === 'Example Central Hospital', json_encode($pl['data'] ?? []));

[$st, $pl] = call($kernel, 'GET', "/providers/$provId", [], $token);
check('provider detail -> 200', $st === 200 && ($pl['data']['type'] ?? '') === 'hospital', "got $st");

[$st, $pl] = call($kernel, 'PATCH', "/providers/$provId", ['city' => 'Johannesburg'], $token);
check('update provider -> 200', $st === 200, "got $st");
[$st, $pl] = call($kernel, 'GET', "/providers/$provId", [], $token);
check('provider city updated', ($pl['data']['city'] ?? '') === 'Johannesburg', json_encode($pl['data'] ?? []));

// Expense linked to a directory provider auto-fills its details.
[$st, $pl] = call($kernel, 'POST', "/cases/$caseId/expenses", [
    'type_code' => 'HOSPITAL_RECEIVING', 'provider_id' => $provId, 'amount' => 1500,
], $token);
check('add expense linked to provider -> 201', $st === 201, "got $st " . json_encode($pl));
[$st, $pl] = call($kernel, 'GET', "/cases/$caseId", [], $token);
$linkedExp = null;
foreach (($pl['data']['expenses'] ?? []) as $e) {
    if (($e['provider_id'] ?? null) == $provId) { $linkedExp = $e; break; }
}
check('expense auto-filled provider name from directory', ($linkedExp['provider_name'] ?? '') === 'Example Central Hospital', json_encode($linkedExp ?? []));

// Viewer cannot create a provider.
[$st, $pl] = call($kernel, 'POST', '/providers', ['name' => 'Nope', 'type' => 'lab'], $viewerToken);
check('viewer cannot create provider -> 403', $st === 403, "got $st");

section('Clients: master list of client companies');

// Create (admin).
[$st, $pl] = call($kernel, 'POST', '/clients', [
    'name' => 'TestMed Scheme', 'ref_number' => 'TM-001',
    'contact_name' => 'Jane', 'contact_number' => '0115550000',
    'email' => 'claims@testmed.example', 'country' => 'South Africa',
], $token);
check('create client -> 201', $st === 201, "got $st " . json_encode($pl));
$clientA = $pl['data']['id'] ?? null;
check('client has id', is_int($clientA) && $clientA > 0);

// Duplicate name -> 409.
[$st, $pl] = call($kernel, 'POST', '/clients', ['name' => 'TestMed Scheme'], $token);
check('duplicate client name -> 409', $st === 409, "got $st");

// Missing name -> 422.
[$st, $pl] = call($kernel, 'POST', '/clients', ['ref_number' => 'X'], $token);
check('client without name -> 422', $st === 422, "got $st");

// List (any authenticated user — the dropdown path).
[$st, $pl] = call($kernel, 'GET', '/clients', [], $viewerToken);
$names = array_column($pl['data']['items'] ?? [], 'name');
check('viewer can list clients -> 200', $st === 200, "got $st");
check('list contains the new client', in_array('TestMed Scheme', $names, true), json_encode($names));

// Search by name.
[$st, $pl] = call($kernel, 'GET', '/clients?q=testmed', [], $token);
check('search clients by name finds it', ($pl['data']['items'][0]['name'] ?? '') === 'TestMed Scheme', json_encode($pl['data'] ?? []));

// Detail.
[$st, $pl] = call($kernel, 'GET', "/clients/$clientA", [], $token);
check('client detail -> 200', $st === 200 && ($pl['data']['name'] ?? '') === 'TestMed Scheme', "got $st");

// Update (admin).
[$st, $pl] = call($kernel, 'PATCH', "/clients/$clientA", ['contact_number' => '0115550001'], $token);
check('update client -> 200', $st === 200, "got $st");
[$st, $pl] = call($kernel, 'GET', "/clients/$clientA", [], $token);
check('client contact updated', ($pl['data']['contact_number'] ?? '') === '0115550001', json_encode($pl['data'] ?? []));

// Role gates: agent can list but not create.
create_test_user('agent1', 'Agent-1', 'agent');
[$st, $pl] = call($kernel, 'POST', '/auth/login', ['username' => 'agent1', 'password' => 'Agent-1']);
$agentToken = $pl['data']['token'] ?? null;
[$st, $pl] = call($kernel, 'GET', '/clients', [], $agentToken);
check('agent can list clients -> 200', $st === 200, "got $st");
[$st, $pl] = call($kernel, 'POST', '/clients', ['name' => 'Nope Co'], $agentToken);
check('agent cannot create client -> 403', $st === 403, "got $st");

// Soft delete (deactivate) — the row stays, active flips to false.
[$st, $pl] = call($kernel, 'DELETE', "/clients/$clientA", [], $token);
check('deactivate client -> 200', $st === 200, "got $st");
[$st, $pl] = call($kernel, 'GET', '/clients', [], $token);
$stillThere = false;
foreach ($pl['data']['items'] ?? [] as $row) {
    if (($row['name'] ?? '') === 'TestMed Scheme' && empty($row['active'])) { $stillThere = true; }
}
check('deactivated client hidden from active list but row preserved', !$stillThere, json_encode($pl['data'] ?? []));
[$st, $pl] = call($kernel, 'GET', "/clients/$clientA", [], $token);
check('deactivated client still fetchable by id', $st === 200 && empty($pl['data']['active']), json_encode($pl['data'] ?? []));

section('Authorization block (schema doc Section 3)');

[$st, $pl] = call($kernel, 'POST', "/cases/$caseId/authorization", [
    'authorized' => true, 'auth_number' => 'AUTH-777',
    'date_admission' => '2026-01-05', 'hospital' => 'TestMed General Hospital',
], $token);
check('save authorization -> 200', $st === 200, "got $st " . json_encode($pl));

[$st, $pl] = call($kernel, 'GET', "/cases/$caseId", [], $token);
check('detail includes authorization', ($pl['data']['authorization']['auth_number'] ?? '') === 'AUTH-777', json_encode($pl['data']['authorization'] ?? []));
check('authorization flag stored', !empty($pl['data']['authorization']['authorized']), json_encode($pl['data']['authorization'] ?? []));

// Up again with a surgery date — upsert, not duplicate.
[$st, $pl] = call($kernel, 'POST', "/cases/$caseId/authorization", ['date_surgery' => '2026-01-09'], $token);
check('re-save authorization (upsert) -> 200', $st === 200, "got $st");
[$st, $pl] = call($kernel, 'GET', "/cases/$caseId", [], $token);
check('upsert kept auth_number', ($pl['data']['authorization']['auth_number'] ?? '') === 'AUTH-777', json_encode($pl['data']['authorization'] ?? []));
check('upsert added date_surgery', ($pl['data']['authorization']['date_surgery'] ?? '') === '2026-01-09', json_encode($pl['data']['authorization'] ?? []));

// Header tracking flags are updatable.
[$st, $pl] = call($kernel, 'PATCH', "/cases/$caseId", ['company_sheet_updated' => true, 'dropbox_synced' => true], $token);
check('update tracking flags -> 200', $st === 200, "got $st " . json_encode($pl));
[$st, $pl] = call($kernel, 'GET', "/cases/$caseId", [], $token);
check('tracking flags stored', !empty($pl['data']['company_sheet_updated']) && !empty($pl['data']['dropbox_synced']), json_encode(array_intersect_key($pl['data'] ?? [], array_flip(['company_sheet_updated', 'dropbox_synced']))));

// Clinical: doc-named fields round-trip.
[$st, $pl] = call($kernel, 'POST', "/cases/$caseId/clinical", [
    'initial_email_subject' => 'RE: Assistance request',
    'notes_initial_request' => 'Free notes from the initial request',
    'previous_illnesses_surgery' => 'Appendectomy 2019',
    'investigations_done' => 'Bloods, CT chest',
], $token);
check('save clinical (doc fields) -> 200', $st === 200, "got $st " . json_encode($pl));
[$st, $pl] = call($kernel, 'GET', "/cases/$caseId", [], $token);
$cl = $pl['data']['clinical'] ?? [];
check('initial_email_subject round-trips', ($cl['initial_email_subject'] ?? '') === 'RE: Assistance request', json_encode($cl));
check('notes_initial_request round-trips', ($cl['notes_initial_request'] ?? '') === 'Free notes from the initial request', json_encode($cl));
check('previous_illnesses_surgery round-trips', ($cl['previous_illnesses_surgery'] ?? '') === 'Appendectomy 2019', json_encode($cl));
check('investigations_done round-trips', ($cl['investigations_done'] ?? '') === 'Bloods, CT chest', json_encode($cl));

// ---------------------------------------------------------------------------
// Summary
// ---------------------------------------------------------------------------
echo "\n" . str_repeat('─', 50) . "\n";
echo "  \033[1m{$PASS} passed\033[0m" . ($FAIL ? ", \033[31m{$FAIL} failed\033[0m" : ', \033[32m0 failed\033[0m') . "\n";
if ($FAIL) {
    echo "\n  Failures:\n";
    foreach ($FAILURES as $f) {
        echo "    • $f\n";
    }
    exit(1);
}
echo "\n  \033[32mAll tests passed.\033[0m\n";
