# Operations improvements

Implementation checklist:
- [x] Connection diagnostics with safe provider checks and webhook freshness.
- [x] Failed campaign recipients with explained errors and guarded retries.
- [x] Workflow previews, immutable revisions, restoration and execution history.
- [x] SLA escalation notifications and optional eligible-agent reassignment.
- [x] Company AI budgets, usage records, quality review and training corrections.
- [x] Assignment periods, reopening history and business-hours response reports.
- [x] Appointment availability, reservations, cancellation, native form mapping and signed website API.
- [x] Tenant isolation, concurrency and regression tests; responsive rendered review.

Existing theme and application permissions apply. No customer messages or payment transactions are used for verification. External provider checks only read account configuration. Existing records are preserved.

## Using Operations

Open **Operations** from the sidebar as a company administrator.

- **Connections:** read-only Meta account checks; safe error explanations; timestamps of the last processed webhook and incoming message. No timestamp means no observation since this release, not proof of an outage. Subscription checks confirm at least one app, not the identity of the app. A controlled test message is still needed for end-to-end delivery verification.
- **Message recovery:** search failed campaign recipients and queue selected temporary rejections. Each recipient can be recovered three times. Meta 131049 marketing-delivery failures become eligible after a minimum 24-hour wait, then 48 and 72 hours after repeated failures. Legacy error descriptions without a code are recognized. The last recipient update is used as a conservative bound on the failure time. Undeliverable recipients show number/app verification steps and remain excluded from bulk retry. Opt-outs, replied recipients, uncertain network sends, stopped campaigns and drip recipients cannot be retried here. Prior attempts are retained in the audit table and inbox. Provider and consent checks still run when the job executes.
- **Workflow testing:** select an automation or visual chat menu, a contact context and sample incoming message. Preview sends nothing. Menu preview follows automatic branches up to the first customer response. Comment, story and elapsed-time triggers require their real events. Restoring a revision disables execution until reviewed. Runtime history records action processing; AI actions may still be queued and delivery status belongs to the inbox. Only changes after this release are reconstructable.
- **SLA escalation:** opt in to administrator notifications, with an optional active eligible-agent pool. Once per unanswered response cycle, the minute scheduler can assign a different agent with the fewest open conversations. No eligible alternate leaves the assignment unchanged. Business-hour calendars apply to escalation timing.
- **AI quality & budgets:** configure a hard monthly request count, per-request output limit and optional estimated cost budget. Enter token prices in one consistent currency. Requests reserve estimated spend before the provider call under a company lock. Provider token usage replaces estimates when available; failed or uncertain requests retain a conservative reservation. Blocked requests do not call the provider. Voice/STT/TTS and services outside the shared text-completion client are excluded. Provider-side billing caps remain the billing authority. Review corrected answers and explicitly add them to a selected company chatbot.
- **Agent reports:** assignment periods, reopening and resolution belong to the historical assignee. Reply cycles use the actual responding user for inbox replies. Business response time excludes closed hours and holidays; resolution time covers the final assignee's period. Filters use UTC start dates, up to 366 days. Earlier events are not backfilled.
- **Appointments:** one concurrent booking per service/resource, 5-480 minute slots, weekly hours, closed dates, minimum notice and a 90-day availability horizon. Conflicts are checked under a resource lock. Cancellation frees a slot. Existing appointments keep their reserved times when service settings change.

## Native form booking

Create a native form under Templates, then map it to an appointment service. It must return `appointment_date` as YYYY-MM-DD and `appointment_time` as HH:mm in the service's time zone, plus an optional `customer_name`; field keys are configurable. Send it through an automation so the issued flow token is saved. A response must match a token sent to the same conversation within the last 24 hours. Submission reserves a slot only if still available and returns a WhatsApp confirmation or an unavailable-slot message. Each issued token has one idempotent reservation. Forms are static: this release does not dynamically populate a live slot picker inside Meta's form or sync Google/Outlook calendars.

## Custom website booking API

Generate a signing secret from Appointments. Keep the secret on your website's server; never include it in browser JavaScript. Rotation immediately invalidates the old secret.

Base path: `/api/booking/{service-uuid}`

- GET `?date=YYYY-MM-DD` returns available slots.
- POST accepts `customerName`, `phone`, `startsAt` (ISO 8601 with time zone), `idempotencyKey` (unique per reservation request). Repeating the same request returns the same reservation. Reusing a key for a different phone or time returns 409.
- DELETE accepts `appointmentId` and cancels only an appointment belonging to that service.

For every request, set `X-Booking-Timestamp` to the Unix time in seconds and `X-Booking-Signature` to the lowercase hex HMAC-SHA256 of `timestamp.METHOD.path-and-query.raw-body`, using the service secret. Timestamps expire after five minutes. Sign the exact bytes sent, including query order and JSON formatting. GET normally has an empty body. POST retries must reuse the same idempotency key. Do not automatically retry an ambiguous outbound WhatsApp message.

```js
import { createHmac, randomUUID } from 'node:crypto';
const path = `/api/booking/${serviceUuid}`;
const body = JSON.stringify({ customerName, phone, startsAt, idempotencyKey: randomUUID() });
const timestamp = String(Math.floor(Date.now() / 1000));
const signature = createHmac('sha256', serverOnlySecret)
  .update(`${timestamp}.POST.${path}.${body}`).digest('hex');
const response = await fetch(`https://creativeconnects.web.id${path}`, {
  method: 'POST',
  headers: { 'Content-Type': 'application/json', 'X-Booking-Timestamp': timestamp, 'X-Booking-Signature': signature },
  body,
});
```

Meta app approval, Embedded Signup configuration and native WhatsApp payment eligibility still require the account owner's provider setup. This release does not manufacture those approvals.

Validation: affected backend regression suites, frontend type checking and production build; rendered mobile/desktop interaction review with mocked APIs. Provider messaging and payments were not exercised against customers.
