=== Orboni for LatePoint ===
Contributors: orboni
Tags: crypto, cryptocurrency, appointments, booking, usdt
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.3
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Take payments for your LatePoint bookings in USDT, USDC, BTC, ETH and more, paid straight to your own wallets.

== Description ==

Orboni adds "Crypto" to LatePoint's payment processors. The customer books in your LatePoint booking form, chooses to pay now with Crypto, presses Submit, picks a coin on Orboni's payment page and pays from any wallet or exchange. The money goes straight to the wallet addresses you set in your Orboni dashboard; Orboni never receives, holds or forwards it. Once the payment is final on the chain, LatePoint records it, marks the order paid and gives the booking its usual status, and its own notifications go out, once.

It is for LatePoint 5.1.0 or later (the free plugin), and one-time payments of a booking, in full or as the deposit your service asks: by a guest or a signed-in customer. It should also work beside LatePoint Pro, which adds to the free plugin rather than replacing it; that is unverified.

**What customers can pay with**

* **USDT** on TRON, Ethereum, BNB Chain, Solana, TON, Polygon, Arbitrum, Optimism and Avalanche
* **USDC** on Ethereum, Base, Solana, Polygon, Arbitrum, Optimism, Avalanche, BNB Chain and Stellar
* **DAI** and **PYUSD**
* **BTC**, **ETH**, **BNB**, **SOL**, **TRX**, **POL**, **AVAX**, **LTC**, **DOGE**, **BCH**, **XRP**, **XLM** and TON's **GRAM**

The payment page offers only the coins you have set a wallet for in the Orboni dashboard.

**How it works**

* The customer picks a service and a time, gives their details and chooses to pay now with Crypto. When they press Submit, LatePoint saves the booking as it saves one paid later: the order Not Paid, the booking Payment Pending. The booking holds its time while the customer pays, and the confirmation sends them on to Orboni's payment page, in their language, with the service, its date and the amount in your currency.
* The page shows the exact amount in the chosen coin, an address and a QR code, and follows the transfer on the chain.
* Orboni tells your site with a signed webhook. The payment is recorded as a LatePoint transaction of Crypto (Orboni), the order's invoice is paid, the order becomes Fully Paid (Partially Paid for a deposit), and the booking gets the status a new booking of its service gets: Approved, or Pending Approval if you approve bookings by hand. The customer comes back to your booking page, where LatePoint reopens the booking's confirmation, saying the payment is complete.
* Without a webhook the plugin still reads the payment back when the customer returns, and checks again by itself: a few minutes after the payment page opens and after it expires, until a day after it expired (Orboni still completes a payment that arrives that late), and every few hours for up to 14 days while a payment is on its way or held for your review.

**Built for real bookings**

* A booking waiting for its crypto payment holds its time, whatever your "Statuses that block timeslot" setting says: no one else can book it while the customer pays. While a payment is on its way, held for your review, or part paid, it keeps holding it.
* A payment page that runs out with nothing paid frees the time: the booking and the order are cancelled, also when money seen on it earlier (a transfer that never confirmed, a payment held for review, part of one) is gone by then. So does a page that cannot be read back (its key removed or replaced, Orboni not reached) a day after it ended, with a note; a payment found on it later is still recorded. While a coin was chosen on one of the booking's payment pages that is still open or ended less than an hour ago (the customer may have sent the payment from an exchange), the booking keeps its time, with a note, and is released if nothing arrives within an hour of that page's end; a payment an older page has that no webhook brought yet is recorded then, and keeps the time while it is on its way. An order with no booking to hold (an event's, a bundle's) is cancelled only then too. A page Orboni kept open past its end counts from when it really ran out. A payment that still arrives within a day brings the booking back while its time is free and ahead. If someone else has booked that time meanwhile, or is booking it that very moment, or it has started, the money is recorded on the order, the booking stays cancelled, never a second booking on one time, the customer is told not to pay again and to contact you, and you get an email to refund them or book another time.
* The customer can pay a released booking again from "Pay with crypto" on its confirmation: it books the same time again while it is still free. The same payment page comes back while it has more than five minutes left, or whatever time it has left once a coin was chosen on it; a new page made in its place closes the old one while nothing is paid on it, no coin was chosen on it and its time has not run out. While a coin was chosen on a page that is still open and asks what is due now (an older one, or one asking another amount or details), no other page is made or reused: the confirmation links back to that page. One asking less (you raised the price since) is left open, and a page for what is due is made. While an older page that may be so cannot be read, no page is made, and the customer is asked to try again in a few minutes. Once its time is taken by someone else or has started, the confirmation says so and offers no link.
* The payment page's back link closes the page while nothing is paid on it and no coin was chosen on it, and frees the booking's time; the confirmation offers "Pay with crypto" to book it again. A page where a coin was chosen is left open (the customer may have sent the payment from an exchange): the booking keeps its time, and the confirmation says so, with the way back to the page while it asks what is due now; so it does when a coin was chosen on another of its pages, the confirmation linking that page. A page with a payment confirming, or one that has just run out, is not closed, so a payment sent in time is never held for review.
* Once an order is paid, with crypto, another way or by hand, its other payment pages where nothing was paid and no coin was chosen, still within their time, are closed at Orboni, so it cannot be paid twice: once the answer to the request that paid it is sent, or, when Orboni's webhook paid it, about a minute later (WP-Cron), or at the order's next check, and only the pages the order had when it was paid, while that payment stands; a page Orboni does not answer about is tried again at the next check. A page where a coin was chosen, or past its time, is left open; a payment that still arrives on it gets a note and an email to send it back.
* Deposits: when a service takes a deposit and the customer pays it, the page asks the deposit. Paid, the order is Partially Paid and the booking gets its status; the rest is paid as you collect it (LatePoint Pro's payment links, or in person). A transaction you add for the deposit counts: the page then asks only what is left of it, and nothing once it is covered.
* Underpaid payments, payments held for your review, and an order whose price you raised after the page was made keep the booking Payment Pending with a note, and you get one email about money that waits for you. A payment whose money leaves the chain (a reorganisation or a double spend) has its transaction deleted, as LatePoint deletes one, so the order's payments, balance and invoices no longer count it (a note keeps its details); the booking is cancelled while it has not started, and you get an email; one that has started is left, and you get an email. While another payment covers part of the order (a transaction you added, or another of its pages paid as well), its bookings are left as they are and you get an email to settle it. Paid in full again, the payment is recorded again without LatePoint's notifications for a new payment a second time, and the booking given back while its time is free; the customer can also pay it again from "Pay with crypto" on the booking's confirmation.
* An order whose price you lower, or part of which you record another way (a transaction you add), gets a payment page for what is due now in place of the one asking more, which is closed, while the customer has not picked a coin on it, nor on another of its pages still open (a payment they may have sent is never cut off; a note says so). Otherwise, or when no new page can be made just then, a payment of more than is left to pay on the order is recorded, with a note and an email to send the difference back.
* A booking you cancel while its order waits for its crypto payment stays cancelled if the money arrives; the order's other bookings get their status, and you get an email to send back its part.
* An order you cancel, or whose booking you cancel or delete, and an order you delete have their payment pages that can still be paid closed at Orboni, a page that ran out less than a day ago included: money that still arrives on one is held for your review in the Orboni dashboard. A page with a payment on its way is left open, and a note says so.
* When the customer cancels their booking themselves (from their account, or the link in their email) after choosing a coin on the payment page, that page is left open for now, since they may have sent the payment from an exchange, and closed an hour after its end. A payment that arrives on it meanwhile is not recorded: you get a note and an email, and the booking stays cancelled.
* You get one email for each thing about money that needs you, on each payment page: a payment held for review or closed part paid, money that is no longer on the chain (a transfer that never confirmed, a payment reversed), money held, part paid or paid on another page of an order that no longer waits for it, more money after it was paid, a payment for an order you cancelled or paid another way. A payment on its way to such a page gets a note, and the email once it lands or leaves the chain. An email your site cannot send is written to the log as not sent, and the order's note says it all the same.
* A paid booking whose status is set back by an order screen that was open before the payment was recorded and saved after it (LatePoint saves every booking's status from the screen), also before an earlier payment of the same page was taken back and paid again, gets a note and an email to set it back; a change you make on purpose gets a note.
* A booking under $1, or in a currency Orboni does not take, is refused on the form before anything is saved. While crypto cannot take a payment it is left off the form when there is another way to pay now; when it is the only one, it stays and the booking is refused, saying why, so LatePoint never books a time unpaid.
* What happened to each order is in its "Crypto payment (Orboni)" box, on the order's screen in LatePoint → Orders.
* Test keys let you try the whole flow before you take real payments, with LatePoint's own payments Environment (Development). Each order keeps the mode it was made in: a test order never gets a live payment page, nor a live one a test page.
* A visitor can try to open 20 crypto payment pages in 10 minutes, whether Orboni opens them or not, and can have 3 crypto bookings holding their time at once. Reopening a page that is still open does not count. An IPv6 visitor is counted by their /64 network.

Crypto is paid when the customer books: it is offered when they choose to pay now, not to pay later, and not on LatePoint's invoice payment form.

Choose your prices' currency under the processor's settings (LatePoint itself keeps only a currency symbol): US, Canadian, Australian, New Zealand, Hong Kong, Singapore and Taiwan dollars, euros, pounds, Swiss francs, złoty, Czech koruna, forints, lei, Danish, Swedish, Norwegian and Icelandic kronur, lira, yen, won, yuan, rupees, rupiah, ringgit, Philippine, Mexican, Argentine and Chilean pesos, baht, shekels, reais, rand, hryvnias, dirhams, riyals and đồng. Orboni turns the amount into dollars at the rate of the day (the European Central Bank's, or the market's for a currency the ECB does not publish), and the customer pays that in the coin they pick. A payment is worth at least $1.

The guide: [orboni.com/docs/latepoint](https://orboni.com/docs/latepoint).

== Installation ==

1. Install and activate the plugin (LatePoint 5.1.0 or later must be active).
2. Sign up at [orboni.com](https://orboni.com), add a project and set the wallet addresses you want to be paid to.
3. In the Orboni dashboard, under Developers → API keys, copy the test secret key (`sk_test_…`) and the live secret key (`sk_live_…`).
4. In WordPress, go to LatePoint → Settings → Payments. Under Payment Processors, switch Crypto (Orboni) on, and paste the keys into Live Secret Key and Test Secret Key. Choose your prices' Currency Code.
5. In the Orboni dashboard, under Developers → Webhooks, add an endpoint at the webhook address shown there (`https://your-site.example/wp-json/orboni-latepoint/v1/webhook`), in test mode and in live mode, and paste their signing secrets (`whsec_…`) into Test Webhook Signing Secret and Live Webhook Signing Secret. Save Settings.
6. Under Other Settings on the same screen, set Environment to Development and book a service with Crypto. Once it works, set it back to Live: new bookings then use the live key.

== Frequently Asked Questions ==

= Does Orboni hold my money? =

No. Customers pay to the wallet addresses you set in your dashboard, and the money is yours from the moment it is on the chain. Orboni watches the chain and tells your site; it never has your keys or your coins.

= When does LatePoint send its notifications? =

As for any booking: LatePoint's "New Booking Notification" goes out when the customer books, with the booking's status, Payment Pending. When the payment is recorded, LatePoint's processes for a booking changed (its new status) and a payment received run, once each. To tell customers their booking is confirmed once they have paid, add a workflow in LatePoint → Automation → Workflows on "Booking Updated" or "Transaction Created". Emails go out once LatePoint → Settings → Notifications has an email processor.

= Does a booking waiting for payment block its time? =

Yes, while its payment page is open or a payment is on its way, whatever "Statuses that block timeslot" says: the plugin counts a crypto booking that is Payment Pending as booked. When the page runs out with nothing paid, the booking is cancelled and its time is free (an hour after its end when a coin was chosen on it, as the customer may have sent the payment from an exchange); so is a booking whose page cannot be read back a day after it ended.

= What if a payment arrives after the page ran out? =

Orboni completes a payment that arrives up to a day after its page expired. If the booking's time is still free and ahead, the booking comes back with the payment. If someone else booked it meanwhile, or it has started, the money is recorded on the order, the booking stays cancelled, and you get an email to refund the customer or book them another time.

= How does the Environment setting work with it? =

While LatePoint's payments Environment is Development, new bookings use the Test Secret Key and take no real money; set it to Live and they use the Live Secret Key. Each order keeps the mode it was made in: its payment pages, a new one from "Pay with crypto" included, are made and read back with the key of that mode.

= What happens if a customer sends too little or too much? =

Too little: the payment page asks for the rest, and the booking keeps its time with a note. If the page expires part paid, it stays so for you to settle with the customer, and you get an email. Too much: the payment is recorded, and the notes say how much arrived in all; send the difference back from your own wallet. Only a payment far above the amount (over twice it, and over $50 more) to a Bitcoin-style address is held for your review in the Orboni dashboard first; the booking keeps its time until you accept it there.

= How do refunds work? =

The money is in your wallet, so you send a refund from there and record it in the Orboni dashboard; then cancel the booking in LatePoint as you would for any refund. LatePoint offers its Refund button only for processors that refund themselves.

= Where are the logs? =

What happened to each order is in its "Crypto payment (Orboni)" box (LatePoint → Orders → the order). Requests and webhooks are written to the site's PHP error log (`wp-content/debug.log` with `WP_DEBUG_LOG` on), each line starting "Orboni for LatePoint:", while the processor's Debug Log is on; errors are written either way. Keys and signing secrets are never logged.

= Is there a limit on crypto payments from one visitor? =

Yes: 20 tries to open a crypto payment page from one address in 10 minutes (an IPv6 address counted by its /64 network), and 3 crypto bookings of one address holding their time at once; reopening a payment page that is still open does not count. Past either, the booking form says why and nothing is saved. The address is the one your server sees, kept only as a salted hash. Behind a proxy or a CDN every customer may arrive from the same address: the `orboni_latepoint_visitor_address` filter can give the visitor's own address (from the header your proxy sets), and `orboni_latepoint_limits` changes the numbers.

= Does it work with LatePoint Pro? =

LatePoint Pro adds to the free plugin, which stays active, so the plugin should work beside it. Pro's coupons, taxes, payment links and extra booking steps were not tried.

= Can I use one Orboni project for several sites? =

Yes. Each site adds its own webhook endpoint, and each one acts only on its own orders.

== External services ==

This plugin connects to Orboni (https://orboni.com), the payment service it exists for. Without it the plugin does nothing.

* **When a customer submits a booking with Crypto chosen, or pays a booking again from its "Pay with crypto" link**, the plugin sends Orboni the amount and currency, what was booked and when, your site's name, the customer's email address and language, the addresses to return the customer to, the booking's LatePoint ids and a short hash of your site's address (to tell your sites apart). Orboni uses them to draw the payment page and to send the customer a receipt.
* **When the customer returns, when a webhook arrives, and in scheduled checks after the payment page is opened, for a day after it expires (up to 14 days while a payment is on its way or held for your review, also on a page of an order that no longer waits for it; every quarter of an hour while a page stays open past its end), and for two days after it is paid**, the plugin asks Orboni for the payment's status by its session id. When the customer leaves the payment page by its back link with nothing paid and no coin chosen on it, the plugin asks Orboni to close that page; when a new page replaces one with nothing paid and no coin chosen on it, to close the old one; when an order or its booking is cancelled or deleted, to close its pages that can still be paid (a page the customer chose a coin on, when they cancel themselves, an hour after its end); when an order is paid, to close its other pages with nothing paid and no coin chosen on them.
* **Orboni sends your site webhooks** about the payment to `/wp-json/orboni-latepoint/v1/webhook`, signed with your endpoint's secret.
* The customer pays on Orboni's own payment page at `https://orboni.com/pay/…`.

Every request carries your Orboni secret key. Orboni's [Terms of Service](https://orboni.com/page/terms-of-service) and [Privacy Policy](https://orboni.com/page/privacy-policy) apply.

== Screenshots ==

1. LatePoint's booking form on its payment step with Crypto, saying where the customer pays.
2. Orboni's payment page: the coin, the amount, the address and its QR code.
3. The processor's settings in LatePoint → Settings → Payments.
4. An order paid with crypto in LatePoint → Orders, with its Crypto payment box.

== Changelog ==

= 1.0.3 =
* When its current payment page runs out unpaid, a booking keeps its time while a coin was chosen on one of its pages that is still open or ended less than an hour ago, and is released if nothing arrives within that hour; a payment on an older page that no webhook brought yet is recorded then (or noted, the booking holding its time, while it is on its way); an older page that cannot be read holds it only while a payment could still arrive in time. An order with no booking to hold (an event's, a bundle's) is cancelled only then too. The back link says so, with the way to the page a coin was chosen on while it asks what is due now. Orboni's webhook never waits for the other pages to be read: when they need reading, a check does it about a minute later (WP-Cron).
* "Pay with crypto" while a coin was chosen on a page that is still open and asks what is due now (an older one, or the current one asking another amount or details) makes no other page and reuses none: the confirmation links back to that page, and says so of an order whose booking was released, never that it keeps its time. One asking less is left open, and a page for what is due is made; the customer's return no longer sends them back to it either. While an older page that may be so cannot be read, nothing is made, and the customer is asked to try again in a few minutes, with the way to do so.
* A page Orboni kept open past its end counts from when it really ran out, also when the webhook, the customer's return or a cancel finds it run out: for the hour a page a coin was chosen on is left open, for whether a late payment can still arrive on it (so an order cancelled closes it), and for the 14-day watch of a payment on its way.
* An order whose price is lowered while a coin was chosen on another of its pages still open keeps its page, with a note once.
* A close kept for later (a paid order's other pages) closes only the pages the order had when it was paid, and only while that payment stands; paid in full again after its money left the chain, the pages made meanwhile are closed too. It is tried again however long ago the order's page ended, and the notes of a page it could not close, or whose key is gone, are written once. One kept by 1.0.2 closes what 1.0.2 would.
* An order screen opened before an earlier payment of the same page was taken back and paid again is told stale too. Its email, and those about money that left the chain, a payment that came too late for its booking, a booking cancelled before its payment arrived and a request that stopped half way, are sent again in a later round.
* A full payment that arrived while the order no longer waited for it (cancelled, paid another way, or paid by another page) is told to the customer as not applied, never as not covering the booking, should the order wait again.
* A page the customer's cancel left open, kept while a check was closing another, is no longer dropped.

= 1.0.2 =
* Once an order is paid (with crypto, another way, or by hand), its other payment pages with nothing paid and no coin chosen on them, still within their time, are closed at Orboni, so it cannot be paid twice. When Orboni's webhook paid it, they are closed about a minute later by WP-Cron (or at the order's next check), never while Orboni waits for the webhook's answer; otherwise once the answer to the request is sent. A page Orboni does not answer about is tried again at the order's next check. An order paid another way no longer closes a page where a coin was chosen, or one past its time.
* The payment page's back link leaves a page where a coin was chosen open, with the booking holding its time, and the confirmation links back to it. "Pay with crypto" reopens such a page whatever time it has left, and a page made for corrected details no longer closes it.
* When the customer cancels their bookings themselves after choosing a coin on the payment page, and none of the order's bookings still waits, that page is left open and closed an hour after its end; a payment that arrives on it meanwhile gets a note and an email, and the booking stays cancelled. Your own cancel still closes it at once.
* While another request is recording the payment, the customer coming back, or pressing "Pay with crypto", is told what the page shows: on its way, held, or not covering what is due now.
* The email to you is logged as sent only when your site's mailer takes it; one it refuses is logged as not sent, and not tried again. The emails about a page's money (held, closed part paid, short, paid over, of the other mode, reversed, paid twice, arrived for an order that no longer waits for it, still not complete after 14 days) are now sent once per page, not once per order.
* New notes and emails: money gone from a page (a transfer that never confirmed, a payment held or part paid that left the chain); money held, part paid or gone on another page of an order that no longer waits for it. More money after an order was paid, and a reversed payment that changed no booking, had a note only: they are emailed too now. Money on its way to a page of an order that no longer waits for it gets a note, and an email once it lands or leaves the chain: such a page is checked for 14 days, as one of an order that waits.
* A paid booking set back by an order screen opened before the payment was recorded and saved after it gets a note and an email; a change made on purpose gets a note.
* A booking whose page Orboni keeps open past its end is no longer released a day after that end: the page is checked again every quarter of an hour while it stays open, and the booking is released once it runs out unpaid.
* A scheduled check that fails is set again for later.
* Uninstalling also removes the plugin's locks, the closes it kept for later (a paid order's other pages, the pages a customer's cancel left open) and their scheduled events.

= 1.0.1 =
* A booking whose payment's money vanished before its page ran out unpaid (a transfer that never confirmed, a payment held for review, part of one) is now released when the page runs out, as any unpaid one is; it kept its time before.
* An order whose price you lower, or part of which you record another way, gets a payment page for what is due, in the customer's language, in place of the one asking more, while no coin is picked on it; a payment of more than is left to pay is recorded with a note and an email to send the difference back.
* A booking cancelled because its money left the chain can be paid again from "Pay with crypto" while its time is free (it was refused as taken).
* A payment whose money leaves the chain while another payment covers part of the order leaves its bookings as they are and emails you; one that cancels a booking emails you too.
* A released booking whose time was taken or has started no longer offers "Pay with crypto" on its confirmation.

= 1.0.0 =
* First release: crypto among LatePoint's payment processors for bookings paid now, in full or by deposit, with a live and a test key that follow LatePoint's payments Environment; the booking holds its time while it is paid and frees it when the page runs out; late payments recorded without ever booking one time twice; a page that cannot be read back released a day after it ended; limits per visitor on tries and on bookings holding their time; LatePoint's notifications once; read-backs without a webhook; "Pay with crypto" to pay a released booking again.
