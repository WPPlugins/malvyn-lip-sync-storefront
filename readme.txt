=== Malvyn Lip Sync Storefront ===
Contributors: malvyn
Tags: ai lip sync, sell lip sync, storefront, stripe, dubbing
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Sell AI lip sync from your WordPress site. Visitors pay your Stripe; jobs draw on your prepaid Lip Sync shelf — you keep the margin.

== Description ==

**Open your own lip sync store for a $40 first shelf load.**

Malvyn Lip Sync Storefront turns your WordPress site into a lip sync storefront. Your visitors bring a talking video and an audio track — a new voice, or a whole new language — pay YOUR price through YOUR Stripe account, and get back the same video with the speaker's lips matched to the new audio, delivered on your site — while you keep the difference between your price and your wholesale cost.

**You are the merchant.** That is the whole design:

* **Your till.** Visitor payments go into your own Stripe account. This plugin creates the checkout with your keys and confirms the payment with Stripe before anything is generated. It never holds, routes, or touches your visitors' money — your customers, your refunds, your storefront.
* **Your shelf.** Lip sync jobs run against prepaid credits on your Lip Sync shelf — its own credit pot, with its own key, separate from any other Malvyn balance you hold. Only lip sync sales draw on the shelf. Every job a visitor buys draws shelf credits at the published rate; you set the retail price on top.
* **Cost transparency, built in.** The pricing screen shows your wholesale credit cost beside the price you set, works out your margin per sale, and warns you in plain language before a price goes live below your cost.

**How a sale works**

1. The visitor adds a source video and an audio track — uploading each file, or pasting a URL for each — and sees your flat price.
2. If both inputs are uploaded files, the visitor ticks a consent box on the form and the files are sent to the Malvyn service before payment, so they can be checked and the job prepared. If either input is a pasted URL, nothing is sent at this stage.
3. They pay on Stripe's hosted checkout, under your account.
4. The plugin confirms the payment with Stripe server-side — only then is the job submitted, spending your shelf credits.
5. The visitor follows progress on a private tracking link (no account needed) and watches or downloads the finished clip right on your page. The clip also lands in your Media Library.
6. If a job fails, your shelf credits are refunded in full, automatically, back to the shelf — and the sale is flagged in your Sales list, because refunding the visitor is yours to do from your Stripe dashboard.

**What you need to run your store**

* **A Malvyn account with a stocked Lip Sync shelf.** Shelf credits are what every job spends. The first load is $40 for 20 credits; reloads are $10 for 5 credits; credits are good for 24 months. When you stock the shelf, the store issues your shelf key automatically — that key, pasted into this plugin's Settings, is the only key the plugin uses.
* **Your own Stripe account.** Visitor payments are made to you, through Stripe Checkout sessions this plugin creates with your keys. Paste your publishable and secret keys into the plugin settings (test keys work for trying the whole flow first).
* **A page for the storefront.** Add the Malvyn Lip Sync Storefront block to a page, or place the `[malvyn_sell_ai_lip_sync]` shortcode. That page is your shopfront: the form, your flat price, and the tracking view all live there.
* **Your price.** Set one flat retail price for a lip sync job. The pricing screen shows the wholesale credit cost of a job beside your price and works out your margin before anything goes live.

**Who it is for**

* **Creators and educators** — sell dubbed and re-voiced versions of talking videos, in any language, from your own site.
* **Coaches and consultants** — let clients order lip-synced versions of their talks, lessons, and announcements.
* **Wedding and event professionals** — sell personalised lip-synced keepsake clips and greetings.
* **Agencies and freelancers** — add a lip sync store to a client's site as a service: they sell, you set it up.
* **Any site owner with traffic** — if people already visit, this gives them something new to buy.

**Guardrails that protect you**

* **Prepaid, always.** The storefront only sells what your shelf balance can cover. When the shelf balance reaches zero, selling pauses automatically and visitors see your paused message — never a paid order you cannot fulfil.
* **Payment before generation, always.** No confirmed payment, no job, no exceptions.
* **A guided setup checklist** walks the whole hookup: connect your Lip Sync shelf, stock it (the free sample pack arrives in your Malvyn Library at stocking), set your price, connect Stripe (test keys first, if you like), and place the storefront with the block or the `[malvyn_sell_ai_lip_sync]` shortcode.

== Installation ==

1. Upload the `malvyn-lip-sync-storefront` folder to `/wp-content/plugins/`, or install the plugin through the WordPress plugins screen.
2. Activate the plugin.
3. Follow **Lip Sync Storefront → Setup**: it checks each prerequisite live and tells you what is missing.
4. Stock your Lip Sync shelf on your Malvyn store account (first load $40 for 20 shelf credits), then paste the shelf key it issues into **Settings** and test the connection.
5. Download the free sample pack from your Malvyn Library — it was delivered when your shelf was stocked — and place its clips on your store page.
6. Set your flat Lip Sync price — the margin table shows your cost and what you keep.
7. Paste your own Stripe publishable and secret keys (test mode first is fine) and test the Stripe connection.
8. Add the **Malvyn Lip Sync Storefront** block to a page, or use the `[malvyn_sell_ai_lip_sync]` shortcode. That page is your shopfront.

== Frequently Asked Questions ==

= What do I need before I can sell? =

Two prerequisites. (1) A Malvyn account with a stocked Lip Sync shelf — shelf credits are the wholesale fuel every job burns. Creating the account is free, and your shelf key is issued automatically on your store account when you make the shelf's first load. The shelf key is the only key this plugin uses; there is no separate provider account to open or provider key to buy. (2) Your own Stripe account, with its publishable and secret keys pasted into the plugin settings — Stripe is the till your visitors pay into. Opening a Stripe account is free and takes a few minutes. The storefront stays paused, showing your message, until both are in place and your shelf balance is above zero.

= What is a shelf, and why does it have its own balance? =

A shelf is a separate credit pot for one store. Your Lip Sync shelf has its own key and its own balance: lip sync sales draw on the shelf only, and nothing else you do with your Malvyn account touches it — and shelf credits never pay for anything else. That keeps this store's costs and margins exactly knowable. The first load on the shelf is $40 (20 credits); reloads are $10 (5 credits) each.

= Who receives the visitor's money? =

You do. Payments are created on your own Stripe account with your own keys and settle to you like any other Stripe payment. The Malvyn service never sees or handles visitor payments; it only counts the shelf credits each job spends.

= What does a job cost me? =

Shelf credits, at the service's published rate: Lip Sync costs 2 credits per 10 seconds of source material, measured on the real audio length by the service — so a longer clip costs proportionally more credits than a short one. Your actual rate is read live from your account and shown in the plugin. Shelf credits are prepaid — a $40 first load (20 credits), then $10 reloads (5 credits each); standard loads work out to $2.00 per credit. The pricing screen turns that into a per-sale cost and margin in your own currency, using a 10-second clip as the reference.

= How long are credits good for? =

Credits are good for 24 months from purchase. We email you a warning 90 days, and again 30 days, before any balance is due to lapse — an expiring balance never arrives as a surprise.

= What happens if a job fails? =

Your shelf credits for that job are refunded in full, automatically, by the service, back to the shelf — you never need to ask. The visitor's payment is separate: it sits in your Stripe account, so refunding the visitor is yours to do. The plugin flags the sale in your Sales list ("visitor paid — refund due from you") with a link straight to the payment in your Stripe dashboard.

= What if my shelf balance runs out mid-day? =

Selling pauses itself. The storefront checks your shelf balance before every checkout; when it cannot cover a job — or reaches zero — visitors see your paused message instead of a checkout, and no payment is taken for a job you cannot start. Reload your shelf and selling resumes on its own.

= How does the visitor get their video? =

On your site. After paying, the visitor lands back on your storefront page, which becomes their private tracking link (an unguessable address — no account or email needed). The finished clip appears there to watch and download, and a copy is also delivered into your Media Library.

= Why does the form ask the visitor to consent to a file transfer? =

When a visitor uploads both files, the files themselves are sent to the Malvyn service before payment so they can be checked and the job prepared — that way a file the service cannot use is refused before any money moves, instead of after. Because the transfer happens before payment, the form explains it in plain language and asks the visitor to tick a consent box (unticked by default). Without that tick, the files are not sent and the sale does not proceed. Visitors who paste URLs instead are not asked: with a URL, nothing is sent until after their payment is confirmed, and then only the URLs are sent.

= I run WooCommerce. Does this use my WooCommerce checkout? =

Not in this version — and the plugin says so openly: it detects WooCommerce and notes it on the setup checklist. In 1.0.0, storefront payments run through the Stripe account you connect directly in the plugin settings. WooCommerce checkout integration is planned for a later version. Your WooCommerce shop itself is untouched either way.

= Can I test before going live? =

Yes. Stripe keys have a test/live switch in the settings. Use test keys and Stripe's test card (4242 4242 4242 4242) to run the full purchase flow end to end without real money.

= Which currencies can I sell in? =

USD, EUR, GBP, CAD, AUD, NZD, CHF, SEK, NOK, DKK, PLN, SGD, HKD, JPY and KRW — the currency you pick in settings is the currency your price is in and your Stripe account charges in.

= Where are finished videos stored? =

In your own site's Media Library, as regular attachments. They stay there even if you deactivate or uninstall the plugin. A visitor's uploaded source files are stored only until their job finishes, then deleted; sources given as URLs are never copied to your site.

== External Services ==

This plugin connects to two external services, for two different jobs:

**The Malvyn generation service** (store.malvyn.ai) creates the media. How a visitor's material reaches the service depends on how the visitor provided it, and the storefront form explains this to the visitor before anything is sent:

* **Both inputs uploaded as files:** the plugin sends the actual video and audio files to the service over HTTPS *before* payment, so the files can be checked and the job prepared. This transfer happens only with the visitor's informed consent: the storefront form carries a plain-language notice and a consent checkbox that is unticked by default, and the files are not forwarded unless the visitor ticks it. The transfer is authenticated with your shelf's API key. After the payment is confirmed, the job is submitted using references to those already-sent files — the service never fetches them from your site. If the visitor does not complete payment, the forwarded files are released and the service deletes them.
* **Either input given as a URL:** nothing is sent before payment. After the payment is confirmed with Stripe, the URLs of the video and audio are sent to the service, which fetches the media from those addresses itself.

In both cases the service processes the job, reports its status, charges and refunds your prepaid shelf credits, and provides the finished file, which the plugin downloads into your Media Library. Separately, a copy of a visitor's uploaded files sits in a private pending folder on your own site only until their job finishes, and is then deleted.

Malvyn generation service Terms of Service: https://store.malvyn.ai/terms
Malvyn generation service Privacy Policy: https://store.malvyn.ai/privacy

**Stripe** (stripe.com) takes the visitor's payment for YOU. The plugin uses your own Stripe account's keys to create a Checkout session and to read that session back and confirm payment before generating. Card details are entered on Stripe's hosted checkout and never touch your site or this plugin.

Stripe Terms of Service: https://stripe.com/legal
Stripe Privacy Policy: https://stripe.com/privacy

== Screenshots ==

1. The storefront on a page, as your visitors see it: add a video and an audio track (upload or URL for each), see your flat price, and check out through your own Stripe.
2. The Setup checklist: connect and stock your Lip Sync shelf, dress the store with the free sample pack, set your price, connect Stripe — each checked live, with the storefront's open/paused state up top.
3. The Sales list: every visitor purchase with what they paid, the shelf credits it burned and got back, its status, and a refund-due flag with a link to the payment in Stripe when a job failed.
4. The visitor's tracking view: after paying, the visitor follows progress on a private link — no account needed — and watches or downloads the finished clip right on your page.

== Changelog ==

= 1.0.0 =
* Initial release: sell Lip Sync from your own WordPress site.
* You are the merchant: visitors pay your own Stripe account through Stripe Checkout; payment is confirmed server-side with Stripe before any job is submitted.
* Prepaid Lip Sync shelf credits with a per-job shelf-balance guardrail — selling auto-pauses at zero shelf balance, showing your own paused message. The shelf balance is separate from any other Malvyn balance, and the shelf has its own key.
* Owner pricing with cost transparency: wholesale cost panel, live margin calculator, and below-cost warnings, with the honest note that longer clips cost proportionally more credits.
* Guided five-step setup checklist: connect the shelf, stock it, dress the store with the free sample pack from your Malvyn Library, set your price, connect Stripe and open.
* Dual-source visitor form: each input (source video, audio) can be an uploaded file or a pasted URL.
* Informed consent for the pre-payment file transfer: when both inputs are uploaded files, the form explains in plain language that the files are sent to the Malvyn service before payment so the job can be prepared, and the visitor must tick an unticked-by-default consent box before anything is forwarded — no tick, no transfer, no sale. URL inputs are sent only after payment, and need no such transfer.
* Private per-purchase tracking links: visitors watch progress and download finished clips on your page; clips also land in your Media Library.
* Failed jobs refund your shelf credits in full, automatically; the sale is flagged in the Sales list as a refund due from you to the visitor.
* Gutenberg block and `[malvyn_sell_ai_lip_sync]` shortcode sharing one storefront, with owner design controls (accent colour, layout, button label).
