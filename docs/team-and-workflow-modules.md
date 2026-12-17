# Team inbox and workflow modules

## Implementation plan

1. Protect marketing sends: shared opt-out handling, queue pacing, bounded retries and completion after delivery attempts finish.
2. Extend the existing inbox: automatic assignment, private mentions, colleague activity, business hours and response metrics.
3. Extend automations: enforce conditions and company boundaries; send real provider messages; add visual branches and consent-based drip sequences.
4. Extend existing Meta tools: native multi-screen forms, interactive templates, approval refresh and verified embedded signup.
5. Validate provider payloads with fake HTTP responses, run regression tests and inspect the authenticated screens at mobile and desktop widths before deploying.

## Where to find the features

| Location | Features |
| --- | --- |
| Settings → Team operations | Round-robin or fewest-open-conversations routing; tag, city/location and pipeline-stage rules; agent pools; time zone, hours, holidays and away message; response target; broadcast pacing; agent performance |
| Inbox → Internal notes | Private notes, teammate mentions and notifications; colleague viewing/typing indicators; waiting-time target |
| Automations → Drip sequences | Approved-template steps with minute/day delays; explicit consent confirmation; optional exact-match enrollment keyword; pause, stop, activity and deletion |
| Chat menus → Edit | Draggable conversation canvas, reply connections and if/else contact conditions; keyboard controls and existing step editors |
| Templates → Native WhatsApp forms | Multi-screen form draft authoring, Meta validation, publishing, deprecation and draft deletion |
| Templates → Template builder | Website buttons, quick replies, phone buttons and image carousel cards; approval status refresh |
| Settings → API connections | Embedded Meta signup; verify number access, subscribe the app to account webhooks and register a standard Cloud API number |
| Commerce → Payments | Existing Razorpay and eligible native WhatsApp payment configuration, verification and payment webhooks |

## Sending and consent

- `STOP`, `Unsubscribe`, `Opt out` and `Stop marketing` suppress marketing broadcasts and cart recovery for the company's matching contact records. `START` or `Subscribe` records a fresh marketing subscription. Starting marketing again does not silently restart abandoned-cart recovery or completed drip enrollments.
- Drip enrollment requires explicit marketing consent. A customer's reply, opt-out or recorded purchase stops later steps. Pausing a sequence holds its steps. Editing steps requires stopping active enrollments first.
- Delayed WhatsApp follow-ups use approved templates. Plain automation replies and native form messages require an open 24-hour customer service window.
- Pacing applies across a company's broadcasts and drip steps. It does not raise Meta's account-specific messaging or quality limits. Explicit transient provider rejections back off; ambiguous network failures are marked failed for review instead of blindly resending.
- A campaign remains active while recipients are pending. Its completed status means submission attempts finished; delivered/read/failed webhook results can continue arriving afterward.
- Carousel review image handles are for template approval. Supply a public HTTPS image URL for each card when creating the campaign.

## Operational details

Routing only selects active users with conversation reply permission. Existing assignments are preserved. Rules are evaluated in order; the first match chooses the pool. Least-busy routing counts open and pending conversations. With no eligible pool, the conversation stays unassigned.

Business hours use ISO weekdays, Monday = 1 through Sunday = 7. Missing days and listed holidays are closed. Each day has one opening and closing interval in the configured time zone. Away replies are limited to once per conversation in 12 hours.

Agent performance describes conversations by their current assignee. First-response tracking begins with the first inbound message recorded after this update and ignores automated replies. Resolution time starts at conversation creation. Existing historical replies are not retroactively classified as human replies.

Colleague activity refreshes while the inbox is visible. Presence expires when a tab closes or stops reporting. Internal notes use their own storage and API; they never enter outbound messaging or public widget history.

Native forms collect information and carry answers between screens. They do not reserve appointment availability or stock. Published forms are immutable. For a Flow imported from Meta, enter its actual initial screen ID in the automation action. Submitted form responses appear in the inbox.

Embedded signup requires an approved/configured Meta app and Facebook Login configuration. Meta still controls business verification, permissions, number eligibility and payment activation. Standard number registration can require the number's existing two-step verification PIN; registration credentials are encrypted and excluded from API resources. Existing manually connected numbers are preserved.

India/Razorpay remains the selected payment integration. Additional payment providers are not required to use Razorpay, and Meta payment eligibility must be verified on the merchant's real account. Tests do not send customer messages or charge payments.
