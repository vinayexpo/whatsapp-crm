# Customer productivity

Open **Team tools** from the workspace menu. All records and permissions are scoped to the signed-in company.

## Saved replies and follow-up tasks

Admins and managers maintain shared saved replies. Agents insert them through **Saved replies** in the inbox or type `/shortcut`. Variables are `{{customer_name}}`, `{{first_name}}`, `{{agent_name}}` and `{{company_name}}`. Insertion fills the draft for review; it does not send automatically.

Create a follow-up from a conversation to link its customer, or create a general task in Team tools. Set an owner, due date and status. Agents manage their own tasks; managers can assign eligible company agents. An open overdue task creates one in-app notification per due-date/owner cycle. Edit its status to done or cancelled when finished.

## AI handover summaries

Open **Handover summary** in a conversation and generate or refresh it. Summaries cover the request, confirmed commitments, unresolved questions and next action from the latest 100 text messages. They are internal, retain the generating agent and timestamp, and use the company's configured AI provider and existing AI budgets. Review important details against the conversation.

## Customer satisfaction

An admin enables automatic ratings under **Team tools > Satisfaction**. It is off by default. Resolving a WhatsApp conversation queues a 1-5 rating request, at most once per conversation in 24 hours. Sending requires an active company, a connected WhatsApp account and an inbound message within the 24-hour service window. Requests outside that window are skipped. Failed or uncertain sends are not automatically retried.

Ratings remain attributed to the agent assigned at resolution. Replies to rating requests do not reopen conversations, start drips or count as campaign replies. The report shows request states, response counts, average score and the share of ratings at 4 or 5.

## Dynamic customer segments

Admins and managers create segments with up to 10 AND conditions: channel, tag, location, pipeline stage, inactivity, paid native purchase or marketing consent. Preview membership before using **Dynamic segment** in the campaign builder. Membership is recalculated when the campaign dispatches, then normal channel, consent and opt-out checks apply. Membership is not continually changed after recipients have been queued. Purchase rules use this app's paid native orders, not external-store order mirroring. Deleting a segment stops scheduled campaigns that still reference it.

## WhatsApp appointment care

1. Create an approved **utility** WhatsApp template with exactly four numbered body variables: customer name, service name, appointment time with timezone and private management URL. Only body and optional footer components are supported for reminders.
2. In **Team tools > Appointment care**, choose the template for a service, enable reminders and set the lead time (1-168 hours).
3. Record explicit appointment-reminder consent. The dashboard checkbox is an attestation of customer permission. Signed website reservations can submit `reminderConsent: true`; native booking forms can submit `appointment_reminders: true`.
4. Retrieve the private customer management link, or let the consented reminder include it. Customers can confirm attendance, choose an available slot, cancel or change reminder consent.

Example template body: `Hello {{1}}, your {{2}} appointment is on {{3}}. Confirm, cancel or reschedule: {{4}}`.

Automatic reminders are off until enabled per service. Existing appointments have no reminder consent by default. The scheduler queues due reminders through the normal paced campaign pipeline. Rescheduling or cancelling invalidates a pending old reminder; an already submitted provider message cannot be recalled. Availability is checked under the same service lock used to reserve slots.

Private links are bearer credentials, expire seven days after the appointment ends, and do not expose the customer's name or phone in the public response. Share only with the appointment holder. Pages use noindex and disable analytics page-view tracking. This feature does not add Google or Outlook calendar sync.

## Verification

Automated checks cover company isolation, role permissions, variables, task ownership and notifications, AI budgets, rating attribution, dynamic dispatch and private booking actions. Browser checks use intercepted API fixtures at mobile and desktop widths; they send no customer messages.
