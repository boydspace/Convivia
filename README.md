# Convivia

Parish event and registration management for WordPress.

**Version 0.22.0 adds the Email Template Designer.** Open an event and select Communications → Email Template Designer to customize its emails or edit the shared default. Styling is off by default.

**Version 0.21.1 adds transparent logos and phone-friendly portrait tickets.** In Settings > Ticket design, select Portrait or Landscape and preview the saved PDF. Existing designs retain their landscape orientation until changed. Transparent PNG/WebP logos and artwork preserve their alpha channel; the QR stays black on white. Existing QR codes and previously issued PDFs remain valid.

**Version 0.21.0 keeps event administration inside a single event workspace.** The event name and active navigation remain visible on Overview, Registrations, Attendees, Characters, Communications, Event day, Settings and Closeout. Settings > Ticket design contains PDF customization and preview; Communications > Tickets contains sending and resending. Settings > Edit event details replaces the detour into the WordPress post editor. Native Gravity Forms and Square configuration remain external. Existing registration data, ticket codes and volunteer access are unchanged.

**Version 0.20.0 attaches the personalized QR admission ticket as a PDF to each paid-attendee welcome email.** Existing welcome settings remain in effect; the former separate automatic ticket-link campaign is retired (pending link messages are skipped, previously sent links still work). Go to Settings > Ticket design to customize the ticket's text, colors, title typeface, logo, background artwork, and QR position. Save and preview an invalid sample PDF; the welcome email self-test also includes a sample PDF. Choose individual guests, whole registration parties or all eligible guests and explicitly confirm to queue standalone PDF resends. Previously welcomed guests are not automatically emailed again. PDF generation uses a private temporary file removed after synchronous mail submission; failed generation does not send an incomplete welcome. Local Media Library artwork requires GD and supported JPEG/PNG/WebP files. QR check-in on both admin and volunteer screens shows an automatic green Welcome confirmation for 2.5 seconds after a successful scan. No success overlay appears for duplicate, invalid or unpaid tickets.

**Version 0.19.0 adds QR admission tickets and camera check-in.** In Event day, open Admission tickets below an eligible registration to view or print each ticket. Tickets have individual codes for complete named rosters; events without individual names receive a single party ticket. In Communications > Email workflow, enable admission ticket emails to queue tickets for eligible existing and future registrations (including test entries, so review these first). Paid events require full verified payment; free active registrations are eligible. Tickets expire at event end and are revalidated against current registration and payment status. Both admin Event day and paired volunteer tablet portal accept camera scans or manual codes and update the existing attendance ledger by AJAX. Duplicate arrivals are rejected; normal undo remains available. Camera frames are decoded locally using the Apache-2.0-licensed jsQR library. HTTPS and browser camera permission are required. Exclude URLs with convivia_ticket (and convivia_checkin) from page/CDN caching. Test with a real registration and paired device before event day.

**Version 0.18.1** shows the confirmed payment total in the payment breakdown header, including while collapsed. The total combines confirmed online payments and recorded cash and checks; unavailable payment data is labeled unavailable.

**Version 0.18.0 simplifies the event workspace.** Overview starts with four key totals, the recommended next action, an expandable full checklist, capacity, and communication status. Payment breakdown is expandable. Use Setup for form availability, payment settings, event details, character mode and lifecycle/duplication controls; Closeout for attendance, payment exceptions and final completion. Registration, attendee, character, communications and event-day tools remain directly accessible. Existing data and workflow safeguards are unchanged.

**Version 0.17.0 adds single-use QR and six-digit PIN pairing for tablets.** In Event day > Volunteer tablet access, generate a pairing code, scan using the tablet camera (or enter the PIN), optionally name the device and pair. Codes expire after five minutes, lock after five failed attempts across clients, and are consumed on first use. A new pairing code does not disconnect previously paired browsers. Refresh the device list and revoke individual or all devices. Sessions expire no later than the event end or twelve hours. Existing 0.16 access codes and sessions must be paired again. The QR is generated locally using the MIT-licensed Project Nayuki QR Code generator (door-qr.js), without transmitting pairing tokens to an external service. No WordPress login is granted. HTTPS and cache exclusions remain required.

**Version 0.16.0 adds AJAX attendance and volunteer tablet access.** Check-in and undo update the roster and totals without navigating away, retaining the search and filter. In Event day, choose the event and open **Volunteer tablet access** to generate a private check-in URL and code. Share the code privately; it is displayed for ten minutes, expires at the event end, and can be revoked or rotated immediately. Volunteer browser sessions last at most twelve hours and never grant WordPress access. Volunteers can check in and undo attendance for that event only, not record payments, export, or edit registrations. The shared volunteer code is logged as Volunteer access, not an individual staff identity. HTTPS is required. Exclude URLs containing `convivia_checkin` from any full-page/CDN caching and verify in a signed-out browser before sharing. This portal requires a working internet connection; Refresh retrieves current attendance, including changes made from other devices.

**Version 0.13.2 adds an event-specific attendee welcome email.** In Communications, customize the message and enable the separate paid-attendee welcome. One personalized email per attendee slot is queued after a full online, cash, or check payment is verified. Shared addresses receive each attendee's message. Existing completed payments are not backfilled; pending mail is rechecked against current payment and attendee details, and duplicate automatic sends are suppressed. WordPress scheduled tasks process the queue; the purchaser's payment receipt remains separate.

**Version 0.13.1 gives specific attendee validation messages on the relevant fields** instead of a generic quantity-field error. Required names and emails, acceptable couple codes, unmatched pairs, and valid payment methods continue to be enforced before payment.

**Version 0.13.0 adds opt-in automatic registration emails and separate confirmed, outstanding and review payment views.** In an advance-payment event, open Communications and enable automatic registration emails after reviewing existing Gravity Forms notifications. New registrations receive a payment-confirmed, cash/check payment-required, or payment-review message based on verified status. Recording full payment for a new offline registration queues its confirmation. Earlier registrations are not automatically emailed. The existing scheduled reminder includes the amount due. Emails use the WordPress scheduled mail queue, with per-entry deduplication, eligibility checks, and delivery-attempt history; an accepted mail request is not proof of inbox delivery.

**Version 0.12.4 fixes attendee table initialization on MySQL and reports specific attendee setup errors.** The database's composite unique index remains verified, and existing Gravity Forms entries and payment records are unchanged.

**Version 0.12.3 explicitly initializes the native admission product inputs and USD price formatting.** Close registration and use **Repair admission pricing** if available for an unused generated form. It preserves the admission amount, field IDs, and configured feeds; Gravity Forms still validates totals normally. Test quantities and payment methods before reopening. Version 0.12.2 fixes Square add-on detection and explains individual registration setup blockers in the workspace. Version 0.12.1 adds a conditional billing address for Square payments. Version 0.12.0 adds configurable advance-payment reservations. Version 0.11.2 improves draft upgrade feed verification and displays event action errors in dismissible dialogs. Version 0.11.1 improved generated registration forms: combined first/last name fields, required individual attendee email addresses, clean form titles, and a distinct admission-ticket menu icon. The guided event workspace and closeout checklist remain available.

## Billing address
- New paid forms with Square enabled include a required native Gravity Forms Address field displayed only for the online payment choice. Cash, check, and free registrations do not require a billing address.
- In the event workspace's Registration form panel, **Add billing address** updates an unused, inactive draft without changing existing field IDs or payment feeds. Existing address fields are not overwritten; review them manually if needed. Forms with existing entries require a manual review in Gravity Forms. Previously active forms remain operational after the plugin update; close and review them before reopening.
- Review the Square card field and feed, map the billing address where supported, and test every payment choice before opening registration. Convivia does not collect card data or copy billing addresses into its attendee roster.

## Advance-payment reservations
- For paid generated forms, use the Payment policy section of the inactive event registration panel. Set a future deadline before the event, enter cash/check payment instructions and optionally select an automatic reminder. Changing the payment timing policy requires an unused form; it does not replace the form ID or payment choice values. Existing advance-payment deadlines may be edited with registration closed. New events can configure the policy in the event creator.
- A submitted registration is provisional until Gravity Forms reports a full expected USD payment or the parish records the full cash/check amount. The workspace shows confirmed and provisional guest counts; the Registrations screen has an Outstanding payments view. Provisional seats still count toward planning capacity until released. Capacity is not a hard admission limit.
- Registration submissions are blocked at the deadline. For advance-payment events, walk-ins and door payment collection are disabled; only fully paid registrations can be checked in or receive character assignments through Convivia. Keep the registration page and form inactive until Square feeds and the generated form are tested.
- One optional automated reminder campaign is queued within the selected window before each event deadline, for clearly unpaid cash/check registrations then present. It depends on WordPress scheduled tasks and the mail system, and eligibility is rechecked before sending. New registrations after the campaign can be reminded manually. There is no automatic cancellation, refund, or cancellation email. After the deadline an administrator can release clearly unpaid offline reservations using the explicit verification checkbox. Released entries are moved to Gravity Forms Trash (not permanently deleted by Convivia); Gravity Forms retention settings apply. Review the payment ledger before releasing seats, and contact the registrant.
## Guided event workspace
- Choose Convivia > Dashboard > Manage event. The checklist recommends the next action from actual event and registration state rather than marking tasks complete merely because a page was visited.
- Add event details, configure registration and payment options, optionally enable character tasks, review registration availability, save named attendees, assign characters, review individual email status, manage arrivals and close out.
- Character tasks are optional for ordinary parish events. Choose the character-based event option in the creator or enable it in the workspace. Events with existing roles retain character steps.
- The generated registration form panel opens/closes the form and updates its event lifecycle together. Completed or archived events cannot be reopened from that panel until the administrator changes their status. Manual forms remain externally managed; an administrator can record a configuration-specific review.
- The summary displays live attendance and confirmed payment amounts, not a bank reconciliation. The guided completion action requires a past event, inactive form, available registration/attendance data without unresolved attendance/quantity discrepancies, and no pending queued emails. The administrator must review outstanding payments and confirm completion; no transactions, registrations or mail are altered.
- The event lifecycle control remains available for manual status management. Merely changing the lifecycle never activates an existing form or sends mail.

## Individual event day
- Before the event, save named attendee rosters in Convivia > Registrations > Attendees. Save complete groups in bulk or manually review them. In Event day, search by contact, individual attendee, character name or registration number.
- Check in and undo each saved named attendee separately. Counts show actual individual arrivals; a partial party remains partially checked in. The existing registration-wide cash/check collection remains separate.
- Existing party check-ins are preserved. An active party check-in and individual check-in cannot coexist for the same registration; a party without saved individual names retains the legacy party check-in option. Changed roster revisions or guest counts are flagged; an administrator can reverse the entire affected record in history and recheck the current names.
- Door volunteers see character names only, never private character instructions. Administrators can print an attendee/character roster with payment and arrival labels; the existing registration-level CSV remains available.
- Generated-form walk-ins use one named attendee per registration and save the attendee roster when possible. Legacy mapped forms retain group walk-ins. No Gravity Forms payment or email workflows are run when creating walk-ins.
- Each individual check/undo preserves a timestamp and operator in the check-in record. A revision predicate and the existing unique active-entry constraint prevent double counting or lost concurrent updates. The v0.8.0 guided registration form creator is retained; existing forms and entries are not modified.

## Character events
1. Open Convivia > Characters and choose an event, or use the Characters card on the event dashboard.
2. Add the roles from your own or licensed event materials: character name, overview, and private instructions. Characters can be created before registration opens.
3. Optionally link two character roles as partners. Partner links are reciprocal; each role can have only one partner.
4. Save the individual attendees through the Attendees screen (bulk save complete form details or edit a registration manually). Assign one saved attendee to each character. Registered couple partners are shown and mismatched role pairings are flagged for manual review.
5. Open the character, review its exact individual email preview and recipient, and explicitly confirm sending. No general campaign or automatic email sends character secrets. Shared email addresses are flagged.
6. The email status records a mail-system acceptance, failure or uncertain result, not delivery confirmation. Already accepted/uncertain messages lock editing and repeat sends until explicitly unlocked after review. A sending reservation is never automatically retried. Unlocking cannot recall previously emailed information.

Character assignments bind to saved attendee revisions and slots; if an attendee record changes or registration is removed, email sending is blocked until the assignment is explicitly reviewed. Character data remains administrator-only, independent from payment records and the public registration form. The limit is 300 roles per event. Character records are not duplicated when an event is copied. No role content is provided with the plugin.

## Guided event setup
1. Activate Gravity Forms, then choose **Convivia > Dashboard > Add event**.
2. Enter the event, per-person USD fee (zero for free events), capacity target, party size (up to ten) and available payment methods.
3. Convivia generates an inactive form with a purchaser contact, quantity-linked admission price, conditional individual attendee fields, dietary restrictions, couple codes and a payment selection. Each attendee is mapped automatically to the individual roster. Individual emails are required for new forms. For an unused, inactive older generated form, choose Upgrade draft form in the event workspace before configuring feeds. Existing forms with entries, active forms and manually mapped forms are not automatically changed.
4. Open the event's Registration form panel. Review the form using Gravity Forms and preview it. If Square is selected, install and connect the official Square add-on, add its card field and configure one active feed charging the form total. Both the card field and feed must be conditional on the online payment choice. The Convivia activation action checks the feed structure; it does not authenticate or verify the Square account.
5. Test the form (including payment choices in a test environment) and activate it from the event panel once ready. Copy the generated shortcode to the event page (e.g., YOOtheme). Inactive forms are not open for registration. The event lifecycle remains a separate planning status.
6. Manage individual attendees through the existing roster. Couple codes only pair two people within the same registration, and are optional. Manual editing remains available.

Capacity is informational, not a hard registration limit. Generated price and field mappings are protected in Convivia's manual event editor. Do not alter generated pricing or mapped fields in Gravity Forms without reviewing the consequences. Square checkout and generated form rendering need integration testing with the installed licensed Gravity Forms and Square add-on before production use.

## Requirements
- WordPress 6.4 or newer
- PHP 8.0 or newer

## Installation
Install the attached `convivia.zip` asset from a published GitHub release. Enable automatic updates in the WordPress Plugins screen if desired. Updates use WordPress's own update machinery, stable releases, and verified SHA-256 ZIP digests. Never install GitHub's autogenerated source archive as a plugin.

## Configure an event
1. Open Convivia > Events > Add Event and enter the name and event details.
2. If Gravity Forms is active, choose a dedicated registration form and save the event.
3. Select the appropriate existing fields for contact and guest information, then save again.
4. The registration URL, capacity, and USD fee are informational; set actual pricing and registration rules in Gravity Forms.

Form changes clear the previous mapping. When Gravity Forms is disabled, existing mappings are retained. Open Convivia > Registrations and choose an event to view its live Gravity Forms entries. A dedicated form per event is required; the roster blocks shared forms.

## Registration and payment reconciliation
- The roster reads active entries directly from Gravity Forms and uses entry payment metadata (including from the Square add-on). It does not contact Square or edit entry payments.
- Map a quantity field for group registrations. Without it, each entry counts as one guest. Invalid quantities or incomplete entry scans suppress the remaining capacity figure.
- Record cash only after receiving it. The amount is the configured USD fee per guest multiplied by the guest quantity; change incorrect event details before recording. Pending, authorized, processing, refunded and other ambiguous payment states cannot be recorded as cash.
- Cash data is stored in a private per-site database ledger with administrator IDs and UTC timestamps. Duplicate active records are blocked by a database unique key. Reversal preserves the original record and never sends a refund. If an online payment later arrives, the roster flags the conflict.
- The history remains available if Gravity Forms is unavailable or the form changes. A recorded cash payment is not written to Gravity Forms; existing confirmation emails and payment feeds remain unchanged.
- Capacity is informational and counts active entries, including unpaid registrations. This release does not enforce capacity or collect payments.

## Communications
- Version 0.15.0 groups messages into a single Email workflow with separate editors for payment required, payment review, payment confirmation, welcome, and cash/check reminder. Legacy receipt opt-in and welcome settings carry forward until changed. Every payment template has a customizable subject and personal message followed by generated payment facts; test sends use fictional data and only the signed-in administrator's account email. Reminder timing is managed in the workflow and retains the existing one-per-deadline rule. Character emails and one-time event reminders/thank-yous link to their existing manual workflows.
- Communications has three separate views: Automatic emails (status, standard-message previews, editable welcome and reminder policy link), Send an email (one-time messages to registration contacts), and Email history (readable delivery states and local timestamps). Existing automation preferences and mail history are preserved.
- Open Convivia > Communications, choose an event, and compose a plain-text message or start with an editable event details, reminder, payment reminder, or thank-you template.
- Select all active registrations, paid, no completed payment, needs review, or an individual entry. Use the mapped registration email field. Duplicate addresses are combined; invalid addresses are skipped. Preview shows an example and the recipient list, and confirmation is required.
- Leave scheduling blank for the next queue run, or pick a future date and time in the WordPress timezone. The preview lasts 15 minutes. A confirmed campaign uses the approved recipient snapshot; new entries are not automatically added. Prior to sending, eligibility and address are rechecked.
- WordPress Cron processes up to 10 messages per minute using the site's existing wp_mail configuration. Configure reliable server cron and SMTP for production. If a campaign is over 24 hours late, pending messages expire rather than sending stale reminders.
- History distinguishes accepted by WordPress, failed, skipped, unknown, expired, and cancelled. Accepted is not proof of inbox delivery. Interrupted or failed sends are never automatically retried. Cancel pending emails from history; already-processing messages cannot be recalled.
- The administrator-only mail ledger retains recipient addresses, subject and status. Pending message bodies are stored until processed or cancelled; expired previews are temporary. This is event-related communication, not a marketing list or consent-management system. Do not use it to send unrelated promotions.

## Event day
- Open Convivia > Event day, choose an event, and search the roster by name or Gravity Forms entry ID. The tablet-friendly list indicates payment and check-in status; refresh for new registrations or changes.
- Check in an entire registered party with one click. The guest count is stored at check-in time, with the administrator/volunteer ID and UTC timestamp. Undo preserves the original record. If quantity changes after check-in, undo and check in again. Check-in does not require a completed payment, since door staff may need to admit guests while resolving payment.
- Walk-ins create an active Gravity Forms entry directly using compatible mapped contact and quantity fields, without running the normal form validation, payment feed, or notifications. This is deliberately an operator-only action; verify any required details or eligibility separately. Record cash and check in after creating the entry. A unique submission token prevents double-creation on repeat clicks. Before retrying an uncertain request, refresh and check the roster.
- Administrators may assign the WordPress role Convivia Door Volunteer to a separate user. This role can view published/private event rosters by name and ID, record walk-ins, check in/undo arrival, and record cash, but cannot manage forms, send messages, reverse cash or export reports. It can access all published/private Convivia events on the site, not only one selected event. Never share administrator credentials.
- Administrators can download an attendance CSV including active registrations, payment and check-in information, and unmatched active check-ins. It includes personal data; store securely. The export guards spreadsheet formula-like values.
- Event day is online-only and is limited to 1,000 active entries. Capacity remains informational; staff are responsible for admission rules. No payment is actually processed by this screen.

## Dashboard
- Convivia opens a dashboard with upcoming/planning, past and archived event views. Each event has a management page with direct links to its settings, registration roster, communications and event-day workspace.
- The event status (Planning, Registration open, Registration closed, Completed, Archived) is organizational only. Changing it does not modify the public Gravity Forms form, stop a queued email, or delete event records. Existing events start in Planning.
- Registration and payment summaries use active entries and the local cash ledger; incomplete scans or unavailable integrations are labeled instead of showing false zeroes. Confirmed USD subtotals exclude refunds, ambiguous states, conflicts, non-USD and unmatched records. They are not settlement or bank reconciliation totals.
- Capacity is informational and requires valid guest quantities. Dashboard scans are limited to 1,000 active entries per event; eight events are displayed per page.
- Duplicate as new event creates a planning draft with location, capacity and fee only. New dates, a separate form and a new registration URL must be configured. No attendees, payments, email campaigns or check-ins are copied.

## Group registrations and attendees
- Event-day check-in uses complete submitted attendee names immediately, even before saving a roster. An existing saved roster takes precedence; saving an unchanged submitted roster preserves attendance identity. Events with mapped attendee details flag missing names for review rather than defaulting to a whole-party check-in.
- The primary Gravity Forms entry is a registration/payment record. Its mapped quantity is the number of guests. Convivia provides a separate Attendees view from the event overview or registration roster.
- For group data, add a multi-column Gravity Forms List field with First name and Last name columns and optional Email, Dietary restrictions, and Couple code columns. Map that List field and the guest quantity. Each row represents one attendee (include the purchaser only if attending). Use a shared simple couple code such as A for exactly two people in the same registration; codes are scoped to the registration, not the event.
- Valid attendee lists appear automatically in the view. Use Save all complete form attendee lists to persist them, or Edit party to enter/correct each guest manually. With no List field mapped, multi-person rosters start with blank attendee slots rather than assuming the purchaser is a guest. A single-guest registration can prefill the primary contact for review.
- Saved rosters are local, revision-checked and never overwritten by bulk imports. If the registered quantity changes after saving, the record is flagged rather than silently dropping or adding people. More attendee rows than registered quantity are blocked until the GF entry is corrected. Limits: 100 attendees per registration and 1,000 active registrations per event.
- Map Preferred payment method to a field with card/online, cash or check choices, if desired. Set Gravity Forms/Square conditional payment feeds yourself. Manual mappings are reviewed when viewing/importing the roster; the guided setup adds pre-submission checks for generated forms only.
- On receipt, record cash or check (optional check number, no bank or routing data) for the group. Existing cash records retain their method, checks are distinguished in ledger history and dashboard, and the unique active payment constraint prevents multiple offline records for the same registration. Received checks are not verified as cleared. Email payment filters consider both cash and check records paid.
- Individual attendee records are groundwork for upcoming character assignments and individual arrival tracking. Existing communications and check-in still operate at the registration/party level in this release.

## Development
- PHP syntax and release metadata tests run on pull requests and main.
- Every push to main runs the PHP test matrix. When the plugin header and VERSION constant specify a new, higher stable version, the workflow builds the ZIP, pins a draft release to the tested commit, verifies GitHub's uploaded SHA-256 digest, then publishes the stable release automatically.
- Bump both version declarations for every deployable change. Already published versions are never replaced; do not reuse their tags. Pull requests never publish releases. Enable auto-updates per WordPress site to install subsequent verified releases.
- Release packaging includes all root-level PHP, JavaScript and CSS runtime files and smoke-tests the actual extracted ZIP before publication to catch missing dependencies (including the attendee welcome module).
- Private event records are stored in WordPress. Do not commit credentials, guest information, or payment data.

## Roadmap
1. Event settings and configurable Gravity Forms mapping (implemented).
2. Registration roster, Gravity Forms payment visibility and auditable one-click cash records (implemented).
3. Notifications, editable templates, filtered and scheduled event reminders (implemented).
4. Event day, walk-ins, check-in and attendance CSV export (implemented).
5. Event dashboard, lifecycle and duplication (implemented).
6. Group attendee rosters and cash/check recording (implemented).

No payment card data is collected or stored by Convivia. Payment processing remains with the configured Gravity Forms payment add-on.


## Email Template Designer

Open an event and select **Communications → Email Template Designer**. Choose **Custom design for this event**, personalize the design, preview a sample and save. Use **Edit Convivia default** to set a shared design for events that inherit it. The default starts in plain text. Selecting **Plain text** on an event bypasses Convivia styling even when the shared design is enabled. Returning to the default keeps your previous custom design available.

Use [event], [parish] and [website] in headings or the footer. The designer uses example guest details and sends tests only to your WordPress account, without attachments. Use the welcome workflow test to check the sample PDF. Actual ticket attachments and payment details remain part of the delivery workflow.

Messages use the design in effect when sent, including messages already queued. Site-wide mail plugins may add another wrapper, so send a test before enabling a design.
