<?php
/**
 * "How the sales funnel works" — plain-English overview above the Sales
 * section's own tab bar (pluscities_sales_subtabs() includes this, so it
 * shows on every Sales page without each one repeating it). Collapsed by
 * default — a reader who already knows the funnel shouldn't have to scroll
 * past it every time.
 *
 * Purely explanatory, no state read — same reasoning as _batch_explainer.php.
 */
?>
<style>
.se-table    { width:100%; border-collapse:collapse; font-size:.88rem; }
.se-table th { text-align:left; padding:7px 10px; border-bottom:1px solid #cbd5e1; font-size:.76rem; text-transform:uppercase; letter-spacing:.04em; color:#64748b; font-weight:700; }
.se-table td { padding:11px 10px; border-bottom:1px solid #f1f5f9; vertical-align:top; }
.se-tab      { font-weight:700; color:#0f172a; white-space:nowrap; }
.se-does     { color:#475569; font-size:.83rem; }
</style>
<details class="card" style="background:#f8fafc;border-left:3px solid #2563eb;margin-bottom:16px;">
    <summary style="cursor:pointer;font-weight:700;font-size:1.02rem;color:#1e3a5f;">
        How the sales funnel works &mdash; one lead, start to finish
    </summary>

    <p class="hint" style="margin:12px 0 4px;">
        Every lead has one ID that follows it everywhere &mdash; <code>MT-10764</code>, for example. The
        same ID links its company page, its activity log, its mailed demo, and (once it's Won) the
        client record in PlusCities. Typing <code>10764</code> or <code>MT-10764</code> into any search
        box on these tabs opens that same company.
    </p>

    <table class="se-table" style="margin-top:10px;">
        <thead>
            <tr>
                <th style="width:16%;">Tab</th>
                <th>Its part in the funnel</th>
            </tr>
        </thead>
        <tbody>
            <tr>
                <td class="se-tab">Prospecting</td>
                <td class="se-does">Where every lead starts &mdash; found by search, filtered, reviewed. Click a business name to open its company page. Check boxes and click <strong>Build demos + printouts</strong> to send a batch of leads into the mail pipeline.</td>
            </tr>
            <tr>
                <td class="se-tab">(a lead's company page)</td>
                <td class="se-does">Opened from any tab by clicking a business name. Shows details, the demo-build button, the activity log (calls, notes, status changes &mdash; newest first), and the status dropdown that drives everything below. Moving a lead to Mailed, Calling, Demo booked, Demo done, Won or Later asks for a next step and date first; moving it to Lost asks for a reason. Once a lead is Won, <strong>Create client</strong> opens the new-client form pre-filled, carrying the same lead ID into PlusCities.</td>
            </tr>
            <tr>
                <td class="se-tab">(build &amp; print, one or many)</td>
                <td class="se-does">A single lead's company page has its own <strong>Build demo + printout</strong> button; Prospecting's checkboxes do the same thing for several at once. Either way it builds the preview page(s) in the background, then <strong>Print all</strong> makes one combined PDF (letter + sample page per lead, in order) plus a matching mailing-labels PDF. <strong>Mark as mailed</strong> sets the status and the next call date automatically &mdash; printing alone never changes the status.</td>
            </tr>
            <tr>
                <td class="se-tab">Today</td>
                <td class="se-does">The day-to-day worklist: Overdue, Calls due today, Demos today. This is where you actually work the phone, not where leads get created.</td>
            </tr>
            <tr>
                <td class="se-tab">Pipeline</td>
                <td class="se-does">The whole board at a glance, one column per status. Drag a card to move it &mdash; the same next-step/date and lost-reason rules apply here as on the company page, since both call the exact same save function underneath.</td>
            </tr>
            <tr>
                <td class="se-tab">Customers</td>
                <td class="se-does">A genuinely separate system from everything above, for the people who've already paid. The upfront Stripe payment is what moves a lead here automatically &mdash; nothing else does (the amount itself isn't fixed and is tracked per customer, not assumed). Linked to its lead only by the lead ID, same as a client record is; no data is duplicated between them. Tracks the sign-up/Stripe link, the setup form, the stage (Needs setup &rarr; Building pages &rarr; Customer review &rarr; Live, counting calls &rarr; Paying monthly &rarr; Ended), and the call count toward 5. "Create client" or "Link existing client" are available as soon as payment lands, not gated on the setup form being filled in.</td>
            </tr>
            <tr>
                <td class="se-tab">Niche Research</td>
                <td class="se-does">Not part of any one lead's journey &mdash; a separate planning tool for deciding which niches are worth prospecting in the first place.</td>
            </tr>
            <tr>
                <td class="se-tab">Parameters</td>
                <td class="se-does">Also not part of a lead's journey &mdash; the mailer letter's own settings (price by trade, the pull quote, the calendar link, the sender phone number).</td>
            </tr>
        </tbody>
    </table>

    <p class="hint" style="margin:14px 0 0;">
        <strong>The short version:</strong> Prospecting finds it &rarr; the company page and the
        build/print step turn it into a mailed packet &rarr; Today and Pipeline are the two ways you
        track it afterward &rarr; it either ends at Lost (with a reason on file), or the upfront payment
        moves it to Customers, where it becomes a client and the real-call/billing lifecycle runs.
    </p>
</details>
