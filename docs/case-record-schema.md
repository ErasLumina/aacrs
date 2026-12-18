# Case Record Schema (Source of Truth)

Derived from the main template:
`archive/.../Templates/New Case Record plus notes_INTERNATIONAL.xlsx`
(sheet: "Case Summary And Notes")

The template is a single-case form with 5 logical sections. This document
distills it into the generic data model. **No organization-specific names**
(e.g. "Africa-Assist Ref #", "Sent to Affinity", "MD Medicus") — those become
configurable/optional fields or belong to org-specific modules.

## Section 1 — Case Header

| Field | Type | Notes |
|---|---|---|
| case_ref | string | Internal reference number (was "Africa-Assist Ref #") |
| status | enum | `IN_PROGRESS`, `CLOSED`, ... (template default: IN PROGRESS) |
| date_opened | date | |
| company_sheet_updated | bool | Tracking flag (was "COMPANY xcel s/sheet updated") |
| dropbox_synced | bool | Tracking flag (was "Dropbox YES / NO") — generic: `synced` |
| estimated_cost | decimal | Was "Estimated Cost / GOP" |
| expenses_incurred | decimal | |

## Section 2 — Parties (3 roles)

The template has three party blocks: **Client Company**, **Member/Patient**,
**Insurance Company**. Model as a `parties` table with `role`.

| role | Fields |
|---|---|
| client_company | name, ref_number (was "CLIENT REF #") |
| member | full_name, id_number, passport_number, patient_id_number, contact_number |
| insurance | name, insurance_number (was "INS #") |

## Section 3 — Authorization

| Field | Type | Notes |
|---|---|---|
| authorized | bool | |
| auth_number | string | |
| date_admission | date | |
| hospital | string | Receiving hospital |
| date_surgery | date | nullable |

## Section 4 — Clinical

| Field | Type | Notes |
|---|---|---|
| diagnosis_initial | text | "Diagnosis: INITIAL REQUEST" |
| diagnosis_final | text | |
| surgery | text | |
| icd10_codes | string | comma-separated |
| initial_email_subject | string | |
| notes_initial_request | text | free notes |
| injury_date | date | |
| injury_description | text | "Description of Incident" |
| age | int | at time of incident |
| other_medical_conditions | text | |
| treatment_to_date | text | |
| current_symptoms | text | |
| referred_to | enum | `HOME_CARE`, `GP`, `HOSPITAL`, other |
| date_symptoms | date | |
| medical_history | text | |
| previous_illnesses_surgery | text | |
| current_medications | text | |
| existing_conditions | text | |
| new_condition | text | |
| investigations_done | text | |

## Section 5 — Expenses (line items)

Header row in template: `Type | Provider Name | Contact Number | Practice Number | Estimated Cost / GOP | Date Invoice Received | Invoice number | Amount | Invoiced`

Expense `type` vocabulary from the template (keep as a seeded lookup table,
extensible):

- Transport: `AIR_AMBULANCE`, `ROAD_AMBULANCE`, `TRANSPORT_OTHER`,
  `TRANSPORT_AT_LOCATION`, `TRANSPORT_AT_DESTINATION`
- Medical: `HOSPITAL_INITIAL`, `HOSPITAL_RECEIVING`, `HOSPITAL_ER`,
  `LABORATORIES`, `X_RAYS`, `DOCTOR`, `ANAESTHETIST`, `PHYSIOTHERAPIST`,
  `ORTHOTIST`, `OXYGEN`
- Travel/lodging: `AIRLINE_TICKET_PATIENT`, `AIRLINE_TICKET_ESCORT_1`,
  `AIRLINE_TICKET_ESCORT_2`, `HOTEL_ACCOMMODATION`, `ESCORT_FEE_1`,
  `ESCORT_FEE_2`
- `OTHER`

Each expense line: `type, provider_name, provider_contact, practice_number,
estimated_cost, invoice_number, invoice_date_received, amount, invoiced (bool)`.

## Section 6 — Case Notes (timeline)

Template: repeating rows of `Date/Time | Name | Notes`.

Model: `case_notes(case_id, author_name, created_at, body)` — append-only
timeline. This is the core of the offline-sync design (see AGENTS.md).

## Suggested Core Tables

```
cases            (header fields, section 1)
case_parties     (case_id, role, name, ref_number, id_number, passport_number, contact_number)
case_authorization (case_id, authorized, auth_number, date_admission, hospital, date_surgery)
case_clinical    (case_id, ...section 4 fields...)
expense_types    (code, label)          -- seeded lookup
case_expenses    (case_id, type_code, provider_name, provider_contact, practice_number,
                  estimated_cost, invoice_number, invoice_date_received, amount, invoiced)
case_notes       (case_id, author_name, created_at, body)
```

## Genericity Rules

1. Organization names never appear in core schema or code.
2. Anything org-specific (ref # prefixes, invoice destinations, brand labels)
   lives in a config file or an org module.
3. Lookup tables (expense types, statuses, referred_to) are seeded data,
   editable via API — not hardcoded.
