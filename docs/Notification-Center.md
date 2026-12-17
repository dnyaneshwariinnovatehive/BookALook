# BookALook notification center

Open **Super Admin → Notifications**. Templates still controls existing event messages. Campaigns lists manual sends and drafts. Automations lists recurring rules. Presets remain inactive until an administrator reviews and activates them.

## Send a first campaign

1. Choose **Create notification**, give it an internal name and select the recipient role. Empty account and salon selections include everyone in the role who meets the rules. Use a specific account for your first trial.
2. Choose **All rules** for customers who meet every condition. Choose **Any rule** to combine alternatives. A specific account or salon selection still restricts the group.
3. Set the activity window. For example, choose 90 days, City equals Pune, Spend at least 2000, Last visit days at least 30 and Upcoming equals 0. Spend uses completed appointment bills in rupees, before any separate refund adjustments. Last visit looks across history. Last booking uses the date a booking was created, even if later cancelled. People with no visit have no last visit date. Use Visits equals 0 with Lifetime to find them.
4. Write the title and body. Add an optional image and choose a tap destination. Linking a customer offer requires a participating salon. The system checks eligibility again during delivery. The cart still determines the final discount.
5. For a split test, write the alternative body. Each account gets a stable A or B assignment within the campaign. For a manual test use **Test with selected accounts**. This sends a real message to up to five selected users, bypassing the regular filters. Eligibility, preferences, quiet hours and daily limits still apply.
6. Review the estimated audience and example message. Missing personalisation, daily limits or eligibility changes can reduce delivery. Stop here to avoid sending. Otherwise confirm or schedule. Times entered use the browser's local time.
7. Check **Campaigns → Report**. A confirmed send creates a scheduled job. Refresh after the scheduler runs. Cancellation stops future batches. It cannot recall inbox rows or pushes already queued.

## Reward reminders

Choose **Automations → Almost there**. Remaining is the number of completed online appointments needed to enter the next tier of the active reward scheme. Only active salons with another tier qualify. The default sends once per salon per next tier when five or fewer appointments remain. Walk-ins do not count. For multiple milestones create separate rules. Avoid overlapping thresholds to prevent several messages at once. A rule evaluated every 30 minutes may miss an exact threshold if several appointments finish together.

Use **New reward tier** for a threshold crossed today and **Coins earned** for the amount earned so far today. The daily rule runs on the first eligible check of the day. A campaign does not grant coins. Owners can open their wallet from the message.

## Delivery and reporting

- Campaigns use the app's promotional preference, which defaults to enabled in the existing settings. Push also requires the push switch, an active registered device and device permission. Users can change campaign preferences in the notification inbox. WhatsApp consent and messages are separate.
- Campaigns wait during quiet hours from 10 PM to 9 AM India time. A delayed push reaching the worker during quiet hours is suppressed. The default cap is two campaign sends per account per day, including tests. Essential booking alerts are independent.
- Counts for a multi-salon reward rule can include multiple branches of one owner. The push estimate reflects registered devices and preferences. Provider acceptance does not prove that a person saw the message.
- Open means the app requested the message detail. Click means the user selected its destination. Attribution assigns a completed booking to the last campaign click in the preceding seven days, based on booking creation time. This estimates billed revenue. A discounted booking may involve another offer.
- Read and delivery counts depend on the notification retention period. App versions reported before this update may show 1.0.0. Collaborator draft conditions cover unpublished salons stored on the server.
- Customer offers linked to a salon open that salon. General offers open Explore. Customers reach refunds through My bookings. Owners have a salon refund list. Collaborators and service providers open the message in their inbox.

## Release checklist

1. Deploy the Laravel code and run the migration before serving the updated inbox endpoints. Verify notice_campaigns, notice_sends and notifications.expires_at. Restart queue workers. Confirm the Laravel scheduler runs each minute and lists notice-campaigns. The runner processes up to 200 accounts per campaign per tick and starts a new automation sweep 30 minutes after a completed sweep. DAILY_CAMPAIGN_LIMIT controls the daily cap.
2. Deploy the website and update both apps for campaign taps, preferences and accurate app version registration. Older installs may display a message without the new actions.
3. Test on dedicated accounts for each role. Check the same phone with both apps, a signed-out device, disabled promotional messages, a cold app launch, expired messages and a multi-branch owner. Verify actual Firebase delivery before a broad rollout.
4. For an urgent stop, pause the automation or cancel the scheduled campaign. Keep the ordinary appointment queue running.

