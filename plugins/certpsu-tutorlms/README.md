# CertPSU TutorLMS Bridge

Issues cert.psu.ac.th certificates to Tutor LMS learners when they complete a
course. Requires the **CertPSU Connector** plugin (active) for the API client.

## Model: one class per course, on-the-fly issuance

- Each course maps to a single CertPSU **class**. The class is created the first
  time a learner completes the course and its id is stored on the course
  (`_certpsu_class_id`).
- When a learner completes the course, the bridge:
  1. ensures the course's class exists (`POST /v2/classes`),
  2. adds the learner as a participant (`POST /v2/classes/{class_id}/participants`),
  3. releases that learner's certificate on-the-fly
     (`POST /v2/classes/{class_id}/participants/{participant_id}/release`, using
     the server-assigned participant id returned by step 2).
- Work runs in the background via Action Scheduler (provided by the connector),
  with retries on transient failures and idempotency per learner + course.

## Configuration

Everything is configurable **per course** on the course editor (the *CertPSU
Certificate* box), with **global defaults** under **Settings → CertPSU
Certificates** that seed every course.

### Where to configure

- **Tutor LMS course builder (3.x)** — a curated set of CertPSU fields appears in
  the **Additional** section (after the certificate selector): enable, template
  id, group, name, certificate text, auto-release, organization id and
  certificate email template. Registered via the Tutor course-builder field API
  (`tutor_after_course_builder_load` + `Tutor.CourseBuilder.Additional.registerField`)
  and saved back to the same course meta.
- **WP-admin course editor** — the full *CertPSU Certificate* metabox (all
  sections incl. endorsers, class dates) on `wp-admin → Courses → edit`.
- **Settings → CertPSU Certificates** — global defaults.

All three write to the same `_certpsu_course_settings` post meta, so they stay
in sync. The builder exposes the common fields; advanced fields live in the
metabox / defaults.

Configurable fields:

- **General** — enable/disable issuance for the course.
- **Connection** — organization id (optional under API v2), certificate +
  endorser email templates.
- **Class** — name, printed name, description, started/ended/issued dates
  (blank = completion date), class date text, instructors (blank = course
  instructors), tags, duplicate policy, auto-send mail, endorse method,
  auto-release.
- **Certificate template** — template id, name, group, certificate/declaration
  text, printed organization name, remark.
- **Learner mapping** — participant name source (display name / first + last)
  and the user-meta key holding the common ID (national ID).
- **Endorsers** — repeatable list (endorser_id, user, name, position,
  requirement, auto-send).

## WordPress Abilities / MCP (administrator only)

### Readiness and retroactive issuance

- `certpsu-tutorlms/get-course-issuance-status` reports configuration presence, template selection, class checkpoint status, blocking reasons and actionable next steps without revealing credentials. Configuration presence is not remote connectivity verification.
- `certpsu-tutorlms/list-retroactive-candidates` paginates native completion records and reports eligibility, active enrollment, issuance status, queue status and ready IDs.
- `certpsu-tutorlms/queue-retroactive-issuance` takes explicit user_ids, defaults to a dry run, and requires dry_run=false, exact expected_ready_user_ids and a reason to enqueue. It never creates completion records. It rechecks policy, configuration, queue and local certificate state under a learner lock, records an audit, and respects auto-release. Counts reflect actual returned scheduler IDs, not hook invocations.
- `certpsu-tutorlms/reconcile-class-checkpoint` previews an interrupted class creation. Apply only after an independent remote review confirms no class was created, using confirm_no_remote_class=true, dry_run=false and a reason. The exact unresolved marker is archived in audit metadata; existing linked classes or saved class IDs are never removed.

The course edit screen's **Sync past completions** link now opens a read-only paginated preview, with an explicit POST confirmation of selected ready learners. Both UI and MCP use the same service. Missing credentials or template prevent automatic enqueue and worker issuance; an existing interrupted class marker is reported as class_creation_not_confirmed, not as proof of absence. Local/remote certificate-link evidence and release-request acceptance are distinguished. No remote match or unsuccessful remote request establishes that no certificate exists.



- `certpsu-tutorlms/get-learner-certificate` accepts course_id, user_id and optional check_remote. Reports local checkpoint provenance, eligibility and pending/running issuance action IDs; optional remote GET checks the mapped participant's release URL or attempts a traceability match by exact course/user IDs. No checkpoint, no matching participant, no URL, and failed lookup are not proof that no certificate exists.
- `certpsu-tutorlms/list-learner-certificates` accepts course_id and up to 50 explicit user_ids (optional check_remote).
- `certpsu-tutorlms/cancel-pending-issuance` defaults to dry_run=true. Applying requires dry_run=false, a reason and the exact expected_action_ids from preview. Cancels pending jobs only for a currently ineligible learner, refuses running/unverified queues and records an audit entry. Does not revoke or delete an external certificate.

The bridge checks native Tutor completion and the optional existing `tlcd_course_completion_allowed` policy before enqueue and again before remote issuance, including queued retries. The optional TutorLMS-MCP filter `tutorlms_mcp_completion_change_allowed` blocks reopen/reset while a local certificate checkpoint or issuance job exists, or relevant queue state is unknown. An empty local state is not proof of remote absence. Review CertPSU's remote records before applying a completion mutation. Revocation is not implemented by the verified API client; reconcile externally before clearing a certificate checkpoint. Local inspection never migrates legacy data. Remote status checks may create API logs.

## Hooks

```php
do_action( 'certpsu_tutorlms_class_created', $course_id, $class_id );
do_action( 'certpsu_tutorlms_participant_added', $course_id, $user_id, $class_id );
do_action( 'certpsu_tutorlms_certificate_released', $course_id, $user_id, $class_id, $participant_id );
```

## Requirements

- PHP 8.2+, WordPress 6.5+
- Tutor LMS (fires `tutor_course_complete_after`)
- CertPSU Connector (active)
