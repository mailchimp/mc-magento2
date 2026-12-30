# Changelog

## [103.4.90](https://github.com/mailchimp/mc-magento2/tree/103.4.90)

[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/103.4.89...103.4.90)

**After upgrading:** once the Pixel is on, refresh the page cache. Pages cached
before that keep the old script until they are refreshed or expire, and with
cookie restriction mode on they can load the Pixel before the shopper accepts
cookies.

**Implemented enhancements:**

- Turn the Pixel on for every connected store view, once, unless someone chose No [\#2435](https://github.com/mailchimp/mc-magento2/pull/2435)

  The Pixel was turned on only when a store view connected. Store views
  connected before 103.4.87, store views that inherit their Mailchimp store
  and store views created later were left off. A new cron job,
  `ebizmarts_pixel_default_on`, turns the Pixel on for each of them once, and
  never over a No: a store view set to No, a `0` saved at website or default
  scope, or a value fixed in `env.php` or `config.php` stays off. Disabled
  store views are skipped until they are enabled.

  Each store view gets one mark in the new table `mailchimp_pixel_provision`,
  so a No given after the job turned the Pixel on stays. A failed request is
  tried again later, up to about 41 hours. One admin notification per run
  names the store views turned on and says where to turn the Pixel off. The
  page cache is marked as invalidated when the Pixel is turned on or off.

  The hourly status report says why the Pixel is off for a store view, and
  which store view it reports for.

**Fixed bugs:**

- Save the Pixel choice at the store view in single-store mode, and log why it stays off [\#2434](https://github.com/mailchimp/mc-magento2/pull/2434)

  In single-store mode a No for the Pixel was saved where it had no effect, or
  not saved at all, and the Pixel stayed on. The configuration page also
  showed the wrong value. Both now use the store view. When the Pixel can't be
  turned on for a new connection, the reason also goes to Magento's system
  log, with the store view.

- Hold the connected site script until the shopper accepts cookies [\#2435](https://github.com/mailchimp/mc-magento2/pull/2435)

  With cookie restriction mode on, the extension printed Mailchimp's connected
  site script on every page, so the Pixel loaded and sent events before the
  shopper accepted cookies. Where the Pixel is on, the script now loads only
  after the shopper accepts. Mailchimp popups come from the same script, so
  they also wait.

**Requirements:** `ebizmarts/mailchimp-lib` 3.0.56 or later.

## [103.4.89](https://github.com/mailchimp/mc-magento2/tree/103.4.89)

[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/103.4.88...103.4.89)

**Fixed bugs:**

- Send Pixel cart adds once, and start the SDK where inline scripts are refused [\#2430](https://github.com/mailchimp/mc-magento2/pull/2430)

  `PRODUCT_ADDED_TO_CART` was sent again on every page load after an add, and
  again for the saved cart on login. Cart adds are now recorded on the server
  when the cart item is saved, once per add, with the quantity added (raising
  a line from 2 to 5 reports 3). Lowering a quantity, removing a line and the
  login cart merge report nothing. Adds are kept per store view and handed to
  the storefront once, from `mailchimp/pixel/atc`, which is never cached.

  `CHECKOUT_STARTED` was missing on the Magento 2.4.7+ checkout, whose Content
  Security Policy refuses Mailchimp's inline SDK loader unless its hash is
  allow-listed. The SDK now starts without the inline script when it is
  refused, and the hashes of the published SDK versions up to 1.26.1 are
  allow-listed.

  On Hyvä no cart add was sent, because the Pixel script needed RequireJS. The
  new storefront script needs no RequireJS and works on Luma and Hyvä.

  `pixel.js` and the `CartPlugin` and `CartItemVariantId` plugins are removed.
  Run `setup:di:compile` after upgrading in production mode.

- Start the Pixel SDK on the live `$mcSite.pixel` object [\#2433](https://github.com/mailchimp/mc-magento2/pull/2433)

  Where the SDK starts without Mailchimp's inline script, it could start on a
  `$mcSite.pixel` object that Mailchimp's site script had already replaced,
  because that script runs twice on the page. `CHECKOUT_STARTED` was then not
  sent on that load. The SDK now always starts on the live object.

**Implemented enhancements:**

- Count Pixel events per store view and day, and report yesterday's totals [\#2431](https://github.com/mailchimp/mc-magento2/pull/2431)

  A new table, `mailchimp_pixel_event_daily`, counts cart adds, checkout
  starts and purchases per store view and day, in the store view's time zone.
  The hourly status report sends the previous day's totals with the store
  view's id, so the Pixel's delivery can be checked against what the store
  recorded. The totals are left out when the Pixel is off for that store view.
  Rows older than 40 days are removed.

## [103.4.88](https://github.com/mailchimp/mc-magento2/tree/103.4.88)

[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/103.4.87...103.4.88)

**Implemented enhancements:**

- Show the QoS service status in the admin and pause sync while the service asks to [\#2416](https://github.com/mailchimp/mc-magento2/pull/2416)

  `mailchimp-lib` 3.0.54 honours a service status returned by the QoS service:
  while it pauses an API key, the library makes no Mailchimp calls for it. The
  admin now shows that status as a notice at the top of every admin page, with
  what it means, what to do, the store views it affects and a reference. It is
  critical while sync is paused, and a warning when a pause is scheduled. It
  goes away on its own when the service resumes sync.

  While a store view is paused, the module skips the work that would only fail:
  the ecommerce sync, the subscriber calls and the webhook calls that need
  Mailchimp. A profile webhook received during a pause keeps the customer's
  stored interest groups. Changes made in Magento during a pause, including
  unsubscribes, are not sent to Mailchimp.

- Stop storing Mailchimp API calls, and remove the support log upload [\#2409](https://github.com/mailchimp/mc-magento2/pull/2409)

  Every Mailchimp API call was saved to `mailchimp_notification` with its full
  request and response, and nothing read that table except the support log
  upload. Calls are no longer stored, and the table is dropped on
  `setup:upgrade`. The "Enable Support" and "Clean support period" settings
  are removed, along with the two statistics crons that fed the table.

**Fixed bugs:**

- Submit the order-success interest form by POST with a form key [\#2406](https://github.com/mailchimp/mc-magento2/pull/2406)

  The interest form on the order success page now posts with a form key, and
  `mailchimp/checkout/success` accepts POST only. Only the submitted groups are
  stored. A request with no order in the checkout session is redirected
  instead of ending in an error.

**Dependencies:**

- The `ebizmarts/mailchimp-lib` floor goes from `>=3.0.52` to `>=3.0.54`, the
  first version that honours a service status. Below it nothing breaks: the
  module finds no service status and nothing is paused. An app/code
  installation running an older library is told so in the admin, as before.

## [103.4.87](https://github.com/mailchimp/mc-magento2/tree/103.4.87)

[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/103.4.86...103.4.87)

**Implemented enhancements:**

- Turn the Mailchimp Pixel on when a store view connects [\#2403](https://github.com/mailchimp/mc-magento2/pull/2403)

  The Mailchimp Pixel is now on by default for newly connected stores, and it
  follows your store's cookie settings. When a save connects a store view to a
  Mailchimp store -- at store view, website or default scope -- the extension
  enables the Pixel on the connected site bound to that Mailchimp store.

  Store views that were already connected are left exactly as they were, and a
  Pixel setting someone chose is never overridden. On a host whose Mailchimp
  store has no connected site of its own the Pixel stays off and the reason is
  logged, because a second site on the same host cannot attribute. A failure
  never blocks the connection: it is logged, the Pixel stays off, and turning it
  on in the configuration tries again. The Pixel toggle is locked until its
  store view is connected, including in single-store mode.

  The extension's status report also carries whether the Pixel is on and
  whether its script is present.

- Point the connect popup at the relay, and open it at the size the consent screen needs [\#2377](https://github.com/mailchimp/mc-magento2/pull/2377)

  "Get API credentials" now opens a single ebizmarts URL instead of Mailchimp's
  authorize endpoint, so the client id and the redirect address no longer ship
  inside the extension. The merchant flow is unchanged: the key is shown to copy
  into the API Key field. The popup opens at 1035x800, the size Mailchimp's
  consent screen needs, a quarter of the way down the screen so the consent
  button stays visible.

- Add a security policy [\#2399](https://github.com/mailchimp/mc-magento2/pull/2399)

  `SECURITY.md` says how to report a vulnerability privately, what makes a
  report useful and what a reporter can expect.

**Fixed bugs:**

- Mirror an unsubscribe wherever Magento makes one, and do not lose it [\#2383](https://github.com/mailchimp/mc-magento2/pull/2383)

  An unsubscribe through the link in Magento's emails, or through the admin
  grid's mass action, never reached Mailchimp on this line: nothing hooked the
  subscriber model's `unsubscribe()`, and the batch sync only sends subscribed
  rows. It is now mirrored to Mailchimp once per unsubscribe, even when
  Magento's own unsubscription email fails to send.

- Compare the webhook key in constant time [\#2393](https://github.com/mailchimp/mc-magento2/pull/2393)

  The key that authenticates Mailchimp's webhook calls was compared with `!=`.
  It is now compared with `hash_equals()`, and a key sent as an array is refused
  with a 403 instead of causing a 500. The key itself is unchanged, so existing
  webhooks keep working.

**Dependencies:**

- Unchanged. The `ebizmarts/mailchimp-lib` floor stays at `>=3.0.52`; nothing in
  this release asks anything new of the library.

## [103.4.86](https://github.com/mailchimp/mc-magento2/tree/103.4.86)

[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/103.4.85...103.4.86)

**This release adds a database column.** `mailchimp_sync_batches` gains
`response_attempts`, so `bin/magento setup:upgrade` is required after updating.

**Fixed bugs:**

- The merge-field map is per store view, not per process [\#2373](https://github.com/mailchimp/mc-magento2/pull/2373)

  `getMapFields()` remembered its result without the store view in the key, and
  the ecommerce cron walks every store view with one helper. So on a
  multi-store-view installation every view after the first synchronised with the
  **first view's merge-field map** -- wrong merge fields written into the
  merchant's audience, with nothing logged and no counter moved.

- The attribute options are per store view too [\#2374](https://github.com/mailchimp/mc-magento2/pull/2374)

  One layer down and found in review of the above. Attribute option labels are
  store-scoped, and an attribute carrying no store id resolves them against
  whichever store view is current -- which the cron changes on every pass. Only
  attributes with a source are affected, which on a stock install is `gender`
  plus any select attribute the merchant added.

- Give up on a batch result that cannot be read, and re-send what it carried [\#2371](https://github.com/mailchimp/mc-magento2/pull/2371)

  A batch whose result could not be downloaded or unpacked was retried on every
  cron run -- re-fetching the status and re-downloading the archive each time --
  until Mailchimp expired it about a week later. It now stops after five
  readings of a finished batch and re-sends what the batch carried rather than
  deleting the sync rows, and the real cause of the failure is logged instead of
  a fixed message that pointed at a missing directory.

  The two admin "get response" buttons gained a distinct message for a batch
  that has not finished yet, which until now could not be told apart from one
  whose response Mailchimp had deleted.

**Implemented enhancements:**

- Carry the configuration snapshot on the extension beacon [\#2372](https://github.com/mailchimp/mc-magento2/pull/2372), [\#2375](https://github.com/mailchimp/mc-magento2/pull/2375)

  The extension's status report now carries how the store view is configured:
  the settings, the merge-field map and the interest groups. It is the one
  diagnostic the older support-log channel held that nothing else replaced, and
  it exists so that channel can be switched off -- that one also carries request
  and response bodies, which is shopper data, and writes them into the
  merchant's own database.

  No merchant-authored text travels: the two settings that are HTML the merchant
  writes are reported as whether they were customised, never as their content.

## [103.4.85](https://github.com/mailchimp/mc-magento2/tree/103.4.85)

[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/103.4.84...103.4.85)

**Implemented enhancements:**

- Name the surface the process is serving [\#2369](https://github.com/mailchimp/mc-magento2/pull/2369)

  The library sees `PHP_SAPI` and nothing else, and that answers a different
  question. `pub/cron.php` refuses to run under the CLI SAPI and then boots the
  framework's `Cron` application, so an installation running cron over HTTP is a
  web process doing a full sync -- and nothing downstream could tell it from a
  shopper's page render.

  The extension now passes the application area and the dispatched action, from
  the three places that construct the API. Guarded three ways: the library method
  is checked because an app/code install pairs whichever library is on disk with
  whichever module is on disk; `getAreaCode()` is allowed to throw, because
  nothing having set an area yet is a normal state rather than an error; and
  `getFullActionName()` is checked because it is not on `RequestInterface`.

  The segments are checked one at a time rather than the value they composed.
  Nothing constrains them to strings, and the concatenation turns whatever they
  were into an ordinary string -- integers compose `1_2_3` and booleans compose
  `1_1_1`, both of which name a route that has never existed. An unrouted request
  composes the bare delimiters and is refused for the same reason.

**Dependencies:**

- The `ebizmarts/mailchimp-lib` floor moves from `>=3.0.51` to `>=3.0.52` [\#2370](https://github.com/mailchimp/mc-magento2/pull/2370)

  3.0.52 is the release that accepts the area and the action. Below it the
  extension's call is guarded and simply does nothing, so this is a floor for the
  feature rather than for correctness -- but an installation below it reports no
  surface at all, which is the state this release exists to end.

  It remains a floor rather than a pin, as it has been since 3.0.44, so an
  installation already resolving to something newer is unaffected.

## [103.4.84](https://github.com/mailchimp/mc-magento2/tree/103.4.84)

[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/103.4.83...103.4.84)

**Implemented enhancements:**

- Ask for the audience's total contacts on the call already being made [\#2365](https://github.com/mailchimp/mc-magento2/pull/2365)
- Ask for total_contacts on the audience collection too [\#2367](https://github.com/mailchimp/mc-magento2/pull/2367)

**Fixed bugs:**

- Ask for total_contacts on every single-audience read, not only the cron [\#2366](https://github.com/mailchimp/mc-magento2/pull/2366)

**Dependencies:**

- The `ebizmarts/mailchimp-lib` floor moves from `>=3.0.49` to `>=3.0.51` [\#2368](https://github.com/mailchimp/mc-magento2/pull/2368)

  3.0.51 is the release that reads the audience collection. Every call site in this
  version now asks for the contact total, and the collection is where the account's
  own audience count comes from -- the figure that says whether an audience nobody
  here looked at exists at all. Against 3.0.50 the extension still asks and nothing
  reads the collection; against anything older the argument is simply ignored.

  It remains a floor rather than a pin, as it has been since 3.0.44, so an
  installation already resolving to something newer is unaffected -- but an
  installation **pinned** below 3.0.51 will not be able to install this release
  until it moves.

## [103.4.83](https://github.com/mailchimp/mc-magento2/tree/103.4.83)

[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/103.4.82...103.4.83)

**Fewer calls to the Mailchimp API from merchant servers:**

- Remember a failed connected-site lookup instead of repeating it every render [\#2358](https://github.com/mailchimp/mc-magento2/pull/2358)
- Load the interest-group tree only when a webhook row needs it [\#2359](https://github.com/mailchimp/mc-magento2/pull/2359)

**Fixed bugs:**

- Do not emit a script tag when the connected-site URL is empty [\#2360](https://github.com/mailchimp/mc-magento2/pull/2360)
- Reject the store dropdown's non-answers, and keep a good list id on a failed lookup [\#2361](https://github.com/mailchimp/mc-magento2/pull/2361)
- Compare the library version as a version, and align the floor it checks [\#2364](https://github.com/mailchimp/mc-magento2/pull/2364)

**Merged pull requests:**

- Say that a partial interest-group load is deliberate [\#2362](https://github.com/mailchimp/mc-magento2/pull/2362)

**Dependencies:**

- The `ebizmarts/mailchimp-lib` floor moves from `>=3.0.47` to `>=3.0.49` [\#2364](https://github.com/mailchimp/mc-magento2/pull/2364)

  3.0.49 is the release that turns contact sharing on wherever nobody has declined.
  It is a floor rather than a pin, as it has been since 3.0.44, so an installation
  already resolving to something newer is unaffected — but an installation **pinned**
  to 3.0.48 will not be able to install this release until it moves.

## [103.4.82](https://github.com/mailchimp/mc-magento2/tree/103.4.82)

[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/103.4.81...103.4.82)

**Implemented enhancements:**

- Report extension status to the ebizmarts service once an hour [\#2341](https://github.com/mailchimp/mc-magento2/pull/2341)
- Let merchants opt out of sharing account contact details [\#2344](https://github.com/mailchimp/mc-magento2/pull/2344)
- Tell the library which Mailchimp store this store view syncs into [\#2350](https://github.com/mailchimp/mc-magento2/pull/2350)
- Report the Magento version in the user agent [\#2353](https://github.com/mailchimp/mc-magento2/pull/2353)

**Fewer calls to the Mailchimp API from merchant servers:**

- Ask a rejected API key once per run, not once per store view [\#2351](https://github.com/mailchimp/mc-magento2/pull/2351)
- Stop resolving the connected-site URL on every page render [\#2354](https://github.com/mailchimp/mc-magento2/pull/2354)
- Fetch interest groups once per store view, and only when they can be used [\#2355](https://github.com/mailchimp/mc-magento2/pull/2355)

**Fixed bugs:**

- Fix profile webhook recreating newsletter subscribers as Not Activated [\#2338](https://github.com/mailchimp/mc-magento2/pull/2338)
- Send the chosen variant in ProductVariantDto.id for configurable products [\#2340](https://github.com/mailchimp/mc-magento2/pull/2340)
- Write a broadcast notification to the inbox once, not once per store view [\#2345](https://github.com/mailchimp/mc-magento2/pull/2345)
- Bound mailchimp_errors with a row ceiling, without overriding anyone [\#2347](https://github.com/mailchimp/mc-magento2/pull/2347)
- Apply the Error fix to the rest of the edge classes [\#2349](https://github.com/mailchimp/mc-magento2/pull/2349)
- Name the store when loading Mailchimp stores [\#2352](https://github.com/mailchimp/mc-magento2/pull/2352)

**Merged pull requests:**

- Keep tests out of release archives [\#2342](https://github.com/mailchimp/mc-magento2/pull/2342)
- Update PixelStateWriter tests to the behaviour that shipped [\#2343](https://github.com/mailchimp/mc-magento2/pull/2343)
- Ship a phpunit configuration for this extension's unit suite [\#2346](https://github.com/mailchimp/mc-magento2/pull/2346)
- Require performance claims to be measured after ANALYZE TABLE [\#2348](https://github.com/mailchimp/mc-magento2/pull/2348)

## [103.4.81](https://github.com/mailchimp/mc-magento2/tree/103.4.81)

[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/103.4.80...103.4.81)

**Fixed bugs:**

- Remove usage of campaign\_id as an attribute in orders API requests [\#2293](https://github.com/mailchimp/mc-magento2/issues/2293)

**Merged pull requests:**

- Fix cart sync gate: block carts until the store is fully synced [\#2336](https://github.com/mailchimp/mc-magento2/pull/2336)
- Harden abandoned-cart restore and escape admin account details [\#2333](https://github.com/mailchimp/mc-magento2/pull/2333)
- Migrate support email to mailchimp@help.ebizmarts.com [\#2332](https://github.com/mailchimp/mc-magento2/pull/2332)

## [103.4.80](https://github.com/mailchimp/mc-magento2/tree/103.4.80)

[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/103.4.79...103.4.80)

**Fixed bugs:**

- CleanIssyncOrphanRows data patch fails on MySQL with error 1093 [\#2327](https://github.com/mailchimp/mc-magento2/issues/2327)
- Harden order sync: wrong Exception import in Model/Api/Order.php lets one bad order abort the whole ebizmarts\_ecommerce cron [\#2321](https://github.com/mailchimp/mc-magento2/issues/2321)
- _markSpecialPrices causes excessive CPU load on large catalogs (full table scan + N+1 queries) [\#2329](https://github.com/mailchimp/mc-magento2/issues/2329)

## [103.4.79](https://github.com/mailchimp/mc-magento2/tree/103.4.79)

[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/103.4.78...103.4.79)

**Implemented enhancements:**

- Pixel integration [\#2280](https://github.com/mailchimp/mc-magento2/issues/2280)
- PHP 8.5 deprecated usage of curl\_close [\#2287](https://github.com/mailchimp/mc-magento2/issues/2287)
- Processing products takes too much time in \_markSpecialPrices [\#2294](https://github.com/mailchimp/mc-magento2/issues/2294)

**Fixed bugs:**

- Concurrent cron writes produce duplicate core\_config\_data rows causing site-wide fatal TypeError [\#2312](https://github.com/mailchimp/mc-magento2/issues/2312)
- Fix deadlock in SaveBefore observer by acquiring IS\_SUBSCRIBER lock before IS\_CUSTOMER [\#2292](https://github.com/mailchimp/mc-magento2/issues/2292)
- Using a second Mailchimp account on a certain Magento scope makes the dropdown list disappear [\#2288](https://github.com/mailchimp/mc-magento2/issues/2288)
- Wrong Exception import in Helper/Data.php breaks catch blocks [\#2290](https://github.com/mailchimp/mc-magento2/issues/2290)
- Array to string conversion warning \(follow-up\) [\#2250](https://github.com/mailchimp/mc-magento2/issues/2250)

## [103.4.78](https://github.com/mailchimp/mc-magento2/tree/103.4.78)

[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/103.4.77...103.4.78)

**Fixed bugs:**

- Error when delete the current mailchimp store and access the configuration [\#2268](https://github.com/mailchimp/mc-magento2/issues/2268)
- New order/cart send product as new [\#2262](https://github.com/mailchimp/mc-magento2/issues/2262)
- Products permanently stuck in SYNCERROR or NEEDTORESYNC [\#2256](https://github.com/mailchimp/mc-magento2/issues/2256)
- Array to string conversion warning [\#2250](https://github.com/mailchimp/mc-magento2/issues/2250)

## [103.4.77](https://github.com/mailchimp/mc-magento2/tree/103.4.77)

[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/103.4.76...103.4.77)

**Implemented enhancements:**

- Send an event every time visit an abandoned cart [\#2233](https://github.com/mailchimp/mc-magento2/issues/2233)

**Fixed bugs:**

- Ebizmarts\MailChimp\Model\Api\Product.php can break during iteration [\#2239](https://github.com/mailchimp/mc-magento2/issues/2239)
- Incorrect DATETIME value: '' [\#2227](https://github.com/mailchimp/mc-magento2/issues/2227)

## [103.4.76](https://github.com/mailchimp/mc-magento2/tree/103.4.76)

[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/103.4.75...103.4.76)

**Implemented enhancements:**

- Feature Request: Store customers email in logs for abandoned baskets. [\#2084](https://github.com/mailchimp/mc-magento2/issues/2084)

**Fixed bugs:**

- Error cleaning the mailchimp\_statistics table [\#2210](https://github.com/mailchimp/mc-magento2/issues/2210)

## [103.4.75](https://github.com/mailchimp/mc-magento2/tree/103.4.75)

[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/103.4.74...103.4.75)

**Implemented enhancements:**

- Add total amount of subscribers to the registration [\#2199](https://github.com/mailchimp/mc-magento2/issues/2199)
- Add data to the registration [\#2192](https://github.com/mailchimp/mc-magento2/issues/2192)

## [103.4.74](https://github.com/mailchimp/mc-magento2/tree/103.4.74)

[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/103.4.73...103.4.74)

**Implemented enhancements:**

- Add flag to sync not salable products [\#2181](https://github.com/mailchimp/mc-magento2/issues/2181)

*Fixed bugs:**

- Patches are not removed after the module uninstallation [\#2170](https://github.com/mailchimp/mc-magento2/pull/2170)
- Add config checking in afterLoadByCustomer [\#2168](https://github.com/mailchimp/mc-magento2/pull/2168)

## [103.4.73](https://github.com/mailchimp/mc-magento2/tree/103.4.73)

[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/103.4.72...103.4.73)

**Implemented enhancements:**

- Change the way that the statistics are synced [\#2167](https://github.com/mailchimp/mc-magento2/issues/2167)

## [103.4.72](https://github.com/mailchimp/mc-magento2/tree/103.4.72)

[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/103.4.71...103.4.72)

**Implemented enhancements:**

- Add support for grouped products [\#2156](https://github.com/mailchimp/mc-magento2/issues/2156)

## [103.4.71](https://github.com/mailchimp/mc-magento2/tree/103.4.71)

[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/103.4.70...103.4.71)

**Implemented enhancements:**

- Add the bundle product itself to the lines of the cart [\#2142](https://github.com/mailchimp/mc-magento2/issues/2142)
- Add the bundle product itself to the lines of the order [\#2136](https://github.com/mailchimp/mc-magento2/issues/2136)


## [103.4.70](https://github.com/mailchimp/mc-magento2/tree/103.4.70)

[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/103.4.69...103.4.70)

**Implemented enhancements:**

- Add clean period for mailchimp\_notification table [\#2118](https://github.com/mailchimp/mc-magento2/issues/2118)
- Add bundle products support [\#2112](https://github.com/mailchimp/mc-magento2/issues/2112)

**Fixed bugs:**

- Add translation for options mergevar [\#2124](https://github.com/mailchimp/mc-magento2/issues/2124)

## [103.4.69](https://github.com/mailchimp/mc-magento2/tree/HEAD)

[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/103.4.68...103.4.69)

**Fixed bugs:**

- Strict CSP compatibility [\#2104](https://github.com/mailchimp/mc-magento2/issues/2104)
- Huge memory usage from ebizmarts\_generate\_statistics cron [\#2098](https://github.com/mailchimp/mc-magento2/issues/2098)

# [103.4.68](https://github.com/mailchimp/mc-magento2/tree/103.4.68)

[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/103.4.67...103.4.68)

**Fixed bugs:**

- SyncStatistics error when the data in mailchimp\_notification is not a valid json [\#2083](https://github.com/mailchimp/mc-magento2/issues/2083)
- PHP 8.4 compatibility [\#2091](https://github.com/mailchimp/mc-magento2/issues/2091)

## [103.4.67](https://github.com/mailchimp/mc-magento2/tree/103.4.67)

[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/103.4.66-p1...103.4.67)

**Fixed bugs:**

- Cron is taking long time \(special price related\) [\#2063](https://github.com/mailchimp/mc-magento2/issues/2063)
- Deprecated Warning in Order.php - Null passed to hash\(\) on orders without email \(PHP 8.3\) [\#2062](https://github.com/mailchimp/mc-magento2/issues/2062)
- Missing description in db_schema.xml results in perpetual "not up to date"-state  [\#2076](https://github.com/mailchimp/mc-magento2/issues/2076)

## [103.4.66-p1](https://github.com/mailchimp/mc-magento2/tree/103.4.66-p1)

[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/103.4.66...103.4.66-1)

**Fixed bugs:**

- Invalid default value in db_schema.xml for datetime column "synced_at" [\#2058](https://github.com/mailchimp/mc-magento2/issues/2058)


## [103.4.66](https://github.com/mailchimp/mc-magento2/tree/103.4.66)

[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/103.4.65...103.4.66)

**Implemented enhancements:**

- Include the Billing and Shipping street in the maps fields [\#2043](https://github.com/mailchimp/mc-magento2/issues/2043)
- Generate support data [\#2041](https://github.com/mailchimp/mc-magento2/issues/2041)
- Put a config to sync only customers with orders [\#2035](https://github.com/mailchimp/mc-magento2/issues/2035)

## [103.4.65](https://github.com/mailchimp/mc-magento2/tree/103.4.65)

[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/103.4.64...103.4.65)

**Implemented enhancements:**

- missing i18n translation [\#1983](https://github.com/mailchimp/mc-magento2/issues/1983)

**Fixed bugs:**

- Merge field value is deleted on the Magento store, but not on Mailchimp [\#1388](https://github.com/mailchimp/mc-magento2/issues/1388)
- Wrong total revenue in MailChimp [\#395](https://github.com/mailchimp/mc-magento2/issues/395)


## [103.4.64](https://github.com/mailchimp/mc-magento2/tree/103.4.64)

[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/103.4.63...103.4.64)

**Fixed bugs:**

- Manage deleted and not salable products [\#2003](https://github.com/mailchimp/mc-magento2/issues/2003)
- Configuration page in Magento's backend takes a long time to load in certain cases [\#2002](https://github.com/mailchimp/mc-magento2/issues/2002)

## [103.4.63](https://github.com/mailchimp/mc-magento2/tree/103.4.63)

[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/103.4.62...103.4.63)

**Implemented enhancements:**

- Add the date to the error grid [\#1972](https://github.com/mailchimp/mc-magento2/issues/1972)

**Fixed bugs:**

- Order status change is not synced when done through webapi [\#1985](https://github.com/mailchimp/mc-magento2/issues/1985)
- Column not found: 1054 Unknown column 'mailchimp\_sync' in 'order clause' [\#1981](https://github.com/mailchimp/mc-magento2/issues/1981)

## [103.4.62](https://github.com/mailchimp/mc-magento2/tree/103.4.62)

[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/103.4.61...103.4.62)

**Fixed bugs:**

- Bad financial status in mailchimp [\#1962](https://github.com/mailchimp/mc-magento2/issues/1962)

## [103.4.61](https://github.com/mailchimp/mc-magento2/tree/103.4.61)

[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/103.4.60...103.4.61)

**Implemented enhancements:**

- Put the inventory\_quantity = 0 when delete a product in magento [\#1945](https://github.com/mailchimp/mc-magento2/issues/1945)

**Fixed bugs:**

- Doesn't search for customer activity for modified orders [\#1951](https://github.com/mailchimp/mc-magento2/issues/1951)
- Abandoned cart button doesn't load the cart when click on it [\#1939](https://github.com/mailchimp/mc-magento2/issues/1939)

## [103.4.60](https://github.com/mailchimp/mc-magento2/tree/103.4.60)

[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/103.4.59...103.4.60)

**Fixed bugs:**

- The token change and can't retrieve the cart from the abandoned cart email [\#1930](https://github.com/mailchimp/mc-magento2/issues/1930)
- Abs fail when discount amount is null [\#1921](https://github.com/mailchimp/mc-magento2/issues/1921)
- Error table prefix [\#1920](https://github.com/mailchimp/mc-magento2/issues/1920)
- Check in webhook cron if the listid is OK when get the groups [\#1914](https://github.com/mailchimp/mc-magento2/issues/1914)

## [103.4.59](https://github.com/mailchimp/mc-magento2/tree/103.4.59)

[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/103.4.58...103.4.59)

**Fixed bugs:**

- "The website with id X that was requested wasn't found. Verify the website and try again" [\#1890](https://github.com/mailchimp/mc-magento2/issues/1890)

## [103.4.58](https://github.com/mailchimp/mc-magento2/tree/103.4.58)

[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/103.4.57...103.4.58)

**Implemented enhancements:**

- Add controls to the webhook cron to exclude stores with no mailchimp store [\#1880](https://github.com/mailchimp/mc-magento2/issues/1880)
- Use the activity API end point to fill the campaign id [\#1866](https://github.com/mailchimp/mc-magento2/issues/1866)

**Fixed bugs:**

- Sometimes the mailchimp\_sync\_modified and mailchimp\_sent fields in mailchimp\_sync\_ecommerce are not synchronized [\#1891](https://github.com/mailchimp/mc-magento2/issues/1891)
- SQL Error on config page right after installation [\#1865](https://github.com/mailchimp/mc-magento2/issues/1865)
- Trinidad & Tobago country incorrectly synced [\#1863](https://github.com/mailchimp/mc-magento2/issues/1863)
- Unescaped output  [\#1841](https://github.com/mailchimp/mc-magento2/issues/1841)
- Cannot save some customers [\#1840](https://github.com/mailchimp/mc-magento2/issues/1840)
- Error "Resource Not Found for Api Call:" when try to access batches grid [\#1834](https://github.com/mailchimp/mc-magento2/issues/1834)
- Magento subscription email sent despite 'Magento always managed emails' set to 'No' [\#1311](https://github.com/mailchimp/mc-magento2/issues/1311)

## [103.4.57](https://github.com/mailchimp/mc-magento2/tree/103.4.57)

[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/103.4.56...103.4.57)

**Fixed bugs:**

- The order is not marked as modified when cancel [\#1822](https://github.com/mailchimp/mc-magento2/issues/1822)
- Unable to assign a customer to another website [\#1818](https://github.com/mailchimp/mc-magento2/issues/1818)

## [103.4.56](https://github.com/mailchimp/mc-magento2/tree/103.4.56)

[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/103.4.55...103.4.56)

**Implemented enhancements:**

- MailChimp Customer Tab Empty [\#1804](https://github.com/mailchimp/mc-magento2/issues/1804)

**Fixed bugs:**

- Call to a member function getId\(\) on null [\#1805](https://github.com/mailchimp/mc-magento2/issues/1805)
- Cannot View Customer Info - Too Few Arguments In Customer.php [\#1802](https://github.com/mailchimp/mc-magento2/issues/1802)

## [103.4.55](https://github.com/mailchimp/mc-magento2/tree/103.4.55)

[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/103.4.54...103.4.55)

**Fixed bugs:**

- Checkout is broken (error in the etc/di.xml) [\#1790](https://github.com/mailchimp/mc-magento2/issues/1790)

## [103.4.54](https://github.com/mailchimp/mc-magento2/tree/103.4.54)

[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/103.4.53...103.4.54)

**Implemented enhancements:**

- Performance: Excessive SQL usage in Sales and Products Grid [\#1759](https://github.com/mailchimp/mc-magento2/issues/1759)
- Remove unused code in Heper/Data.php [\#1753](https://github.com/mailchimp/mc-magento2/issues/1753)

**Fixed bugs:**

- Upgrade to 103.4.53 caused UPDATE on over 60% of the existing \(old\) orders [\#1772](https://github.com/mailchimp/mc-magento2/issues/1772)
- ebizmarts\_ecommerce job unchecks "Use Default Value" checkbox for some product attributes [\#1758](https://github.com/mailchimp/mc-magento2/issues/1758)
- Check if the Abandoned cart is enabled, the ecommerce must be enabled [\#1745](https://github.com/mailchimp/mc-magento2/issues/1745)

## [103.4.53](https://github.com/mailchimp/mc-magento2/tree/103.4.53)

[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/103.4.52...103.4.53)

**Fixed bugs:**

- Cannot upgrade to latest version due to patch error [\#1732](https://github.com/mailchimp/mc-magento2/issues/1732)

## [103.4.52](https://github.com/mailchimp/mc-magento2/tree/103.4.52)

[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/103.4.51...103.4.52)

**Implemented enhancements:**

- Optimize the product grid to avoid access the ecommerce table [\#1714](https://github.com/mailchimp/mc-magento2/issues/1714)
- Optimize the order grid to avoid access the ecommerce table [\#1708](https://github.com/mailchimp/mc-magento2/issues/1708)
- Add an option in the configuration page to modify the timeout in the Mailchimp api connections [\#1697](https://github.com/mailchimp/mc-magento2/issues/1697)
- Add links to campaign and member in mailchimp in the order grid [\#1690](https://github.com/mailchimp/mc-magento2/issues/1690)

**Fixed bugs:**

- The sync of orders fails if the order has no billing address [\#1720](https://github.com/mailchimp/mc-magento2/issues/1720)

## [103.4.51](https://github.com/mailchimp/mc-magento2/tree/103.4.51)

[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/103.4.50...103.4.51)

**Implemented enhancements:**

- Put tracking\_number when the order is shipped [\#1667](https://github.com/mailchimp/mc-magento2/issues/1667)
- Create a grid to show our cronjobs in the cron\_schedule  [\#1648](https://github.com/mailchimp/mc-magento2/issues/1648)
- Create JS code that automatically enables ecommerce syncing when abandoned cart syncing is disabled [\#1633](https://github.com/mailchimp/mc-magento2/issues/1633)

**Fixed bugs:**

- Invoice and shipment pluging doesn't work [\#1668](https://github.com/mailchimp/mc-magento2/issues/1668)
- Error fetching store ID row in batch grid [\#1656](https://github.com/mailchimp/mc-magento2/issues/1656)
- Duplicate entries in the stores grid [\#1650](https://github.com/mailchimp/mc-magento2/issues/1650)
- Resync subscribers and Resync products always resyncs default store [\#1640](https://github.com/mailchimp/mc-magento2/issues/1640)
- Database schema needed for batch grid won't be created after upgrading module as opposed to installing it [\#1627](https://github.com/mailchimp/mc-magento2/issues/1627)
- Bad class name [\#1613](https://github.com/mailchimp/mc-magento2/issues/1613)
- Fail phpcs test [\#1607](https://github.com/mailchimp/mc-magento2/issues/1607)

## [103.4.50](https://github.com/mailchimp/mc-magento2/tree/103.4.50)

[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/103.4.49...103.4.50)

**Implemented enhancements:**

- Clean the error table automatically based on a configuration setting [\#1577](https://github.com/mailchimp/mc-magento2/issues/1577)
- Slow-query optimization for product special prices [\#1569](https://github.com/mailchimp/mc-magento2/issues/1569)
- Create grid in admin that shows batch information [\#1465](https://github.com/mailchimp/mc-magento2/issues/1465)

**Fixed bugs:**

- The carts are not deleted from mailchimp when are converted in an order [\#1595](https://github.com/mailchimp/mc-magento2/issues/1595)
- Add a button to fix the chimpstatic js in the frontend [\#1584](https://github.com/mailchimp/mc-magento2/issues/1584)

## [103.4.49](https://github.com/mailchimp/mc-magento2/tree/103.4.49)

[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/103.4.48...103.4.49)

**Implemented enhancements:**

- Query optimization for special prices [\#1535](https://github.com/mailchimp/mc-magento2/issues/1535)

**Fixed bugs:**

- Wrong query when load the configuration page and use db prefix [\#1557](https://github.com/mailchimp/mc-magento2/issues/1557)
- The subcribe at the bottom doesn't work [\#1551](https://github.com/mailchimp/mc-magento2/issues/1551)
- "Magento always manage emails" configuration blocking default Magento newsletter confirm email sending [\#1545](https://github.com/mailchimp/mc-magento2/issues/1545)
- Wrong column name in mailchimp\_stores [\#1533](https://github.com/mailchimp/mc-magento2/issues/1533)

## [103.4.48](https://github.com/mailchimp/mc-magento2/tree/103.4.48) (2022-08-18)

[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/103.4.47...103.4.48)

**Implemented enhancements:**

- Point the wiki to the github wiki [\#1522](https://github.com/mailchimp/mc-magento2/issues/1522)

**Fixed bugs:**

- Observer name "sales\_order\_save\_after" is too generic. [\#1516](https://github.com/mailchimp/mc-magento2/issues/1516)
- Error saving configuration when install the extension for the first time [\#1510](https://github.com/mailchimp/mc-magento2/issues/1510)

## [103.4.47](https://github.com/mailchimp/mc-magento2/tree/103.4.47) (2022-08-15)

[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/103.4.46...103.4.47)

**Implemented enhancements:**

- Add a button to truncate the error table BUT not to retry the objects with erros [\#1498](https://github.com/mailchimp/mc-magento2/issues/1498)
- Change the footer subscribe button and open a popup with the mailchimp form to subscribe [\#1487](https://github.com/mailchimp/mc-magento2/issues/1487)
- Large mailchimp\_sync\_ecommerce table with unused registers [\#1475](https://github.com/mailchimp/mc-magento2/issues/1475)

**Fixed bugs:**

- Custom boolean customer attribute not synced correctly to Mailchimp [\#1474](https://github.com/mailchimp/mc-magento2/issues/1474)
- Migrate the update data to the patches approach [\#1472](https://github.com/mailchimp/mc-magento2/issues/1472)

## [103.4.46](https://github.com/mailchimp/mc-magento2/tree/103.4.46) (2022-07-19)

[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/103.4.45...103.4.46)

**Implemented enhancements:**

- Rewrite "This MailChimp account is not connected to Magento" label to make it more clear [\#1448](https://github.com/mailchimp/mc-magento2/issues/1448)
- Add a synchorization column in the customer grid [\#1439](https://github.com/mailchimp/mc-magento2/issues/1439)
- Add a synchorization column in the product grid [\#1438](https://github.com/mailchimp/mc-magento2/issues/1438)
- Add button on backend to create the abandoned cart automation [\#1432](https://github.com/mailchimp/mc-magento2/issues/1432)
- Use declarative schema for magento 2.4 [\#1403](https://github.com/mailchimp/mc-magento2/issues/1403)

**Fixed bugs:**

- Missing fields in Cart.php on db call [\#1460](https://github.com/mailchimp/mc-magento2/issues/1460)
- Wrong field map value when is null [\#1425](https://github.com/mailchimp/mc-magento2/issues/1425)
- Can't get the response file from a batch [\#1414](https://github.com/mailchimp/mc-magento2/issues/1414)
- Unmark the modified flag in the ecommerce table when an object is synced [\#1408](https://github.com/mailchimp/mc-magento2/issues/1408)
- Don't use Zend\_Db\_Select::COLUMNS [\#1405](https://github.com/mailchimp/mc-magento2/issues/1405)

## [103.4.45](https://github.com/mailchimp/mc-magento2/tree/103.4.45)

[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/103.4.44...103.4.45)

**Implemented enhancements:**

- Query optimization for ecommerce table [\#1391](https://github.com/mailchimp/mc-magento2/issues/1391)
- Add the possibility  to send the company as a merge field [\#1369](https://github.com/mailchimp/mc-magento2/issues/1369)
- Make uninstall [\#1347](https://github.com/mailchimp/mc-magento2/issues/1347)
- Performance Issue During Product Import [\#1309](https://github.com/mailchimp/mc-magento2/issues/1309)

**Fixed bugs:**

- Add php 8.1 compatibility for magento 2.4.4 [\#1377](https://github.com/mailchimp/mc-magento2/issues/1377)
- Subscribers are not added to mailchimp [\#1359](https://github.com/mailchimp/mc-magento2/issues/1359)
- The sync fails when an order contains a deleted product [\#1330](https://github.com/mailchimp/mc-magento2/issues/1330)
- Problem syncing country with customer address [\#1329](https://github.com/mailchimp/mc-magento2/issues/1329)
- Chimpstatic wrong url when change the mailchimp store [\#1322](https://github.com/mailchimp/mc-magento2/issues/1322)
- Error creating the webhook, wrong webhook url [\#1316](https://github.com/mailchimp/mc-magento2/issues/1316)

## [103.4.44](https://github.com/mailchimp/mc-magento2/tree/103.4.44)

[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/103.4.43...103.4.44)

**Implemented enhancements:**

- Add option in the error grid to link to the register with error [\#1279](https://github.com/mailchimp/mc-magento2/issues/1279)

**Fixed bugs:**

- Incorrect image url with some extensions \(p.e. cloudinary extension\) [\#1288](https://github.com/mailchimp/mc-magento2/issues/1288)
- Modify order totals to $0 when order is cancelled [\#1272](https://github.com/mailchimp/mc-magento2/issues/1272)
- Popup doesn't work in magento 2.4 [\#1266](https://github.com/mailchimp/mc-magento2/issues/1266)
- Typo at https://github.com/mailchimp/mc-magento2/blob/develop-2.3/Model/Api/Order.php\#L29 [\#1249](https://github.com/mailchimp/mc-magento2/issues/1249)
- Deleting error records causes database lockup [\#1242](https://github.com/mailchimp/mc-magento2/issues/1242)
- Change the echo with helper-\>log in https://github.com/mailchimp/mc-magento2/blob/develop-2.3/Observer/Adminhtml/Product/ImportAfter.php\#L40 [\#1228](https://github.com/mailchimp/mc-magento2/issues/1228)
- ImportAfter observer is throwing exceptions if the \_store column is not present in the import data [\#1224](https://github.com/mailchimp/mc-magento2/issues/1224)
- Error retrieving the response of a batch from mailchimp [\#1204](https://github.com/mailchimp/mc-magento2/issues/1204)
- Avoid duplicate entries in the stores grid [\#1217](https://github.com/mailchimp/mc-magento2/issues/1217)
- Compatibility  mc-magento2 103.4.43 with Slider Revolution Responsive Magento Extension 6.2.15  [\#1209](https://github.com/mailchimp/mc-magento2/issues/1209)
- Unable to create a new Mailchimp Store in admin [\#1208](https://github.com/mailchimp/mc-magento2/issues/1208)

## [103.4.43](https://github.com/mailchimp/mc-magento2/tree/103.4.43)

[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/102.3.42...103.4.43)

**Implemented enhancements:**

- Add a button in the admin to resync all products [\#1184](https://github.com/mailchimp/mc-magento2/issues/1184)
- Missing indexes on mailchimp\_errors [\#1162](https://github.com/mailchimp/mc-magento2/issues/1162)
- Ignore modified items when flagging store as synced [\#1140](https://github.com/mailchimp/mc-magento2/issues/1140)
- Only fetch specific columns from sales\_order [\#1134](https://github.com/mailchimp/mc-magento2/issues/1134)
- Error table never getting cleaned up [\#1107](https://github.com/mailchimp/mc-magento2/issues/1107)

**Fixed bugs:**

- Change the low value for date sync to a valid one [\#1192](https://github.com/mailchimp/mc-magento2/issues/1192)
- Exclude the bundle and grouped products for the product collection [\#1191](https://github.com/mailchimp/mc-magento2/issues/1191)
- The product image url don't contain the secure url if Use Secure URLs on Storefront is ON [\#1179](https://github.com/mailchimp/mc-magento2/issues/1179)
- Mark products as modified when use import products from the admin [\#1167](https://github.com/mailchimp/mc-magento2/issues/1167)
- Issue with "Magento Always Manage Emails" when Unsubscribing from a Customer Account [\#1157](https://github.com/mailchimp/mc-magento2/issues/1157)
- errors in cron related to ebizmarts\_webhooks [\#1152](https://github.com/mailchimp/mc-magento2/issues/1152)
- Ecommerce order send loop [\#1112](https://github.com/mailchimp/mc-magento2/issues/1112)
- Problem with suscription [\#1106](https://github.com/mailchimp/mc-magento2/issues/1106)
- Allow more than 10 interest inside a group [\#1103](https://github.com/mailchimp/mc-magento2/issues/1103)
- observer name that breaks Magento 2 DOM XML [\#1102](https://github.com/mailchimp/mc-magento2/issues/1102)
- CSP Whitelist Support [\#1097](https://github.com/mailchimp/mc-magento2/issues/1097)
- Infinite loop on customer account creation if email present in newsletter subscribers list [\#1090](https://github.com/mailchimp/mc-magento2/issues/1090)
- The confirmation email is sent twice because the getImportMode \(\) method cannot be honored [\#1089](https://github.com/mailchimp/mc-magento2/issues/1089)
- Ecommerce Cron error "Requested country is not available." [\#1084](https://github.com/mailchimp/mc-magento2/issues/1084)
- Subscribing for a second time does not work. [\#1078](https://github.com/mailchimp/mc-magento2/issues/1078)

## [102.3.42](https://github.com/mailchimp/mc-magento2/tree/102.3.42)

[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/102.3.41...102.3.42)

**Implemented enhancements:**

- Create custom field mapping [\#1025](https://github.com/mailchimp/mc-magento2/issues/1025)

**Fixed bugs:**

- Subscribing for a second time does not work. [\#1078](https://github.com/mailchimp/mc-magento2/issues/1078)
- Invalid date format when use mysql 8 [\#1066](https://github.com/mailchimp/mc-magento2/issues/1066)
- Unable to capture the order for a campaign [\#1065](https://github.com/mailchimp/mc-magento2/issues/1065)
- Notice: Undefined index: image\_url Model/Api/Product.php [\#1059](https://github.com/mailchimp/mc-magento2/issues/1059)
- Multistore product sync wrong name  [\#1055](https://github.com/mailchimp/mc-magento2/issues/1055)

## [102.3.41](https://github.com/mailchimp/mc-magento2/tree/102.3.41)

[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/102.3.40...102.3.41)

**Implemented enhancements:**

- Coupon Codes \(Promo Codes\) Do Not Send to Mailchimp With Order Data [\#1032](https://github.com/mailchimp/mc-magento2/issues/1032)

**Fixed bugs:**

- "Unable to unserialize value." issue avoids ecommerce syncing. This happens some times when "Send Promo Codes and Promo Rules" is enabled [\#1035](https://github.com/mailchimp/mc-magento2/issues/1035)
- Fallback to JQueryUI Compat activated. [\#1034](https://github.com/mailchimp/mc-magento2/issues/1034)
- Abandoned Cart revenue not showing on Mailchimp account [\#1033](https://github.com/mailchimp/mc-magento2/issues/1033)

## [102.3.40](https://github.com/mailchimp/mc-magento2/tree/102.3.40)

[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/102.3.39...102.3.40)

**Implemented enhancements:**

- Add magento 2.4 compatibility [\#1027](https://github.com/mailchimp/mc-magento2/issues/1027)

## [102.3.39](https://github.com/mailchimp/mc-magento2/tree/102.3.39)

[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/102.3.38...102.3.39)

**Implemented enhancements:**

- Licensing? [\#996](https://github.com/mailchimp/mc-magento2/issues/996)

**Fixed bugs:**

- Typo in campaigncatcher.js causing Javascript error [\#1015](https://github.com/mailchimp/mc-magento2/issues/1015)
- The mailchimp groups are not shown correctly in the customer account [\#1009](https://github.com/mailchimp/mc-magento2/issues/1009)
- Improper call to interest-categories in the webhook processing [\#1002](https://github.com/mailchimp/mc-magento2/issues/1002)
- MapFields not getting synced when configured in storeView. [\#998](https://github.com/mailchimp/mc-magento2/issues/998)
- Eternal Spinning gif after invalid API key has been entered in the configuration [\#990](https://github.com/mailchimp/mc-magento2/issues/990)
- Syncing customer group changed some customers group id to 0 [\#989](https://github.com/mailchimp/mc-magento2/issues/989)
- Issue syncing DOB merge field [\#987](https://github.com/mailchimp/mc-magento2/issues/987)
- JS error on product page with slow internet [\#912](https://github.com/mailchimp/mc-magento2/issues/912)

## [102.3.38](https://github.com/mailchimp/mc-magento2/tree/102.3.38)

[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/102.3.37...102.3.38)

**Implemented enhancements:**

- Optimize MailChimp JS block [\#895](https://github.com/mailchimp/mc-magento2/issues/895)
- Optimize MailChimp JS block [\#891](https://github.com/mailchimp/mc-magento2/pull/891) ([andrey-legayev](https://github.com/andrey-legayev))

**Fixed bugs:**

- Incorrect import in Webhook controller [\#976](https://github.com/mailchimp/mc-magento2/issues/976)
- The street line 3 is not synced in orders [\#963](https://github.com/mailchimp/mc-magento2/issues/963)
- Loading screen stuck when attempting to save the API key. [\#940](https://github.com/mailchimp/mc-magento2/issues/940)
- \[Performance Issue\] HTTP calls to mailchimp on every page request and config cache flush [\#939](https://github.com/mailchimp/mc-magento2/issues/939)
- Strong check for interest groups [\#932](https://github.com/mailchimp/mc-magento2/issues/932)
- Take the first date value from storeview scope. [\#931](https://github.com/mailchimp/mc-magento2/issues/931)
- Bad management of the groups in the webhooks [\#926](https://github.com/mailchimp/mc-magento2/issues/926)
- Error grid, bad data when try to sort for one field 3 times [\#922](https://github.com/mailchimp/mc-magento2/issues/922)
- Uncaught TypeError: strpos\(\) expects parameter 1 to be string, null given in vendor/magento/module-theme/Controller/Result/JsFooterPlugin.php:44 in Magento 2.3.3 [\#920](https://github.com/mailchimp/mc-magento2/issues/920)
- JS error on product page with slow internet [\#912](https://github.com/mailchimp/mc-magento2/issues/912)
- Invalid API key error when attempting to update settings. [\#906](https://github.com/mailchimp/mc-magento2/issues/906)
- Typo in Ecommerce cron when mark an object with error [\#900](https://github.com/mailchimp/mc-magento2/issues/900)
- Error in cron when split databases [\#887](https://github.com/mailchimp/mc-magento2/issues/887)
- Make changes to pass code sniffer [\#881](https://github.com/mailchimp/mc-magento2/issues/881)
- Fix catching campaign with enabled Varnish FPC [\#874](https://github.com/mailchimp/mc-magento2/issues/874)
- Fix incorrect import in Webhook controller [\#973](https://github.com/mailchimp/mc-magento2/pull/973) ([ihor-sviziev](https://github.com/ihor-sviziev))

## [102.3.37](https://github.com/mailchimp/mc-magento2/tree/102.3.37)

[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/102.3.36...102.3.37)

**Implemented enhancements:**

- Make strong check for the API key [\#849](https://github.com/mailchimp/mc-magento2/issues/849)
- Add alt text to the order grid in the mailchimp sync image [\#810](https://github.com/mailchimp/mc-magento2/issues/810)
- Send the merge\_fields for customers [\#790](https://github.com/mailchimp/mc-magento2/issues/790)

**Fixed bugs:**

- Do not add anything to frontend if module disabled [\#866](https://github.com/mailchimp/mc-magento2/issues/866)
- Made sure a missing "simple\_sku" won't break the entire sync [\#862](https://github.com/mailchimp/mc-magento2/issues/862)
- Not all batches are saved when multi store enabled [\#857](https://github.com/mailchimp/mc-magento2/issues/857)
- Mark orders with error to not try to re-sync [\#841](https://github.com/mailchimp/mc-magento2/issues/841)
- PayPal Express orders sync fails - Last name is NULL [\#840](https://github.com/mailchimp/mc-magento2/issues/840)
- Bad management of old batches [\#821](https://github.com/mailchimp/mc-magento2/issues/821)
- Bad batches management [\#817](https://github.com/mailchimp/mc-magento2/issues/817)
- Bad way to test if the json\_encode fails [\#805](https://github.com/mailchimp/mc-magento2/issues/805)
- Rename delete customer account option [\#801](https://github.com/mailchimp/mc-magento2/issues/801)
- Orders with no products are not marked as synced [\#797](https://github.com/mailchimp/mc-magento2/issues/797)
- Re sync the subscriber when the customer is modified [\#786](https://github.com/mailchimp/mc-magento2/issues/786)
- Use always the md5 of the customer email to identify the customer [\#782](https://github.com/mailchimp/mc-magento2/issues/782)
- Error when select a website scope in config [\#773](https://github.com/mailchimp/mc-magento2/issues/773)
- Change the Resync Customers button [\#768](https://github.com/mailchimp/mc-magento2/issues/768)
-  ebizmarts\_ecommerce has an error [\#767](https://github.com/mailchimp/mc-magento2/issues/767)
- Unhandled `Magento\Framework\Serialize\Serializer\Json::\(un\)serialize` calls [\#758](https://github.com/mailchimp/mc-magento2/issues/758)

## [102.3.36](https://github.com/mailchimp/mc-magento2/tree/102.3.36)

[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/102.3.35...102.3.36)

**Implemented enhancements:**

- Take the version from the composer.json [\#759](https://github.com/mailchimp/mc-magento2/issues/759)

## [102.3.35](https://github.com/mailchimp/mc-magento2/tree/102.3.35)

[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/102.3.34...101.2.35)

**Implemented enhancements:**

- Show the amount of list subscribers [\#740](https://github.com/mailchimp/mc-magento2/issues/740)
- Wrong error message in order grid [\#710](https://github.com/mailchimp/mc-magento2/issues/710)
- Add a button to re sync customers [\#702](https://github.com/mailchimp/mc-magento2/issues/702)
- Encrypt sensitive data [\#701](https://github.com/mailchimp/mc-magento2/issues/701)
- Some exceptions are not added into logs, making it hard to find the error message. [\#700](https://github.com/mailchimp/mc-magento2/issues/700)

**Fixed bugs:**

- Remove error message when resend an item with error [\#719](https://github.com/mailchimp/mc-magento2/issues/719)
- Error message 'Resource Not Found' on creating new customers [\#715](https://github.com/mailchimp/mc-magento2/issues/715)
- Don't delete the cart from ecommerce table when the order is made [\#706](https://github.com/mailchimp/mc-magento2/issues/706)
- Success unsubscription, if subscribe again doesn't send confirm subscription emails [\#696](https://github.com/mailchimp/mc-magento2/issues/696)
- Customer and subscriber with same email sent to mailchimp with different id [\#692](https://github.com/mailchimp/mc-magento2/issues/692)
- Order is not marked to resync when the credit memo comes via magento API [\#687](https://github.com/mailchimp/mc-magento2/issues/687)
- Order is not marked to resync when the invoice comes via magento API [\#682](https://github.com/mailchimp/mc-magento2/issues/682)
- Order is not marked to resync when the shipment comes via magento API [\#678](https://github.com/mailchimp/mc-magento2/issues/678)
- Multistore with different Mailchimp account wrong synchronization on customer delete/unsubcribe from magento admin [\#674](https://github.com/mailchimp/mc-magento2/issues/674)
- MySQL error during setup:upgrade after module install \(with split database Magento EE feature enabled\) [\#664](https://github.com/mailchimp/mc-magento2/issues/664)

## [102.3.34](https://github.com/mailchimp/mc-magento2/tree/102.3.34)

[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/1.3.33...102.3.34)

**Implemented enhancements:**

- Add link to Terms of service [\#641](https://github.com/mailchimp/mc-magento2/issues/641)
- Delete the Cart register in the sync\_commerce table when confirm the order [\#626](https://github.com/mailchimp/mc-magento2/issues/626)
- Add some other logs [\#602](https://github.com/mailchimp/mc-magento2/issues/602)
- Clean the maichimp\_sync\_batches table [\#598](https://github.com/mailchimp/mc-magento2/issues/598)
- Avoid getByEmail calls when sending Orders and Carts to Mailchimp [\#468](https://github.com/mailchimp/mc-magento2/issues/468)
- Put a column in the order grid to show if the order was synced [\#140](https://github.com/mailchimp/mc-magento2/issues/140)

**Fixed bugs:**

- Change the version numeration to meet the magento marketplace requirements [\#649](https://github.com/mailchimp/mc-magento2/issues/649)
- Save the email in the quote only with the agreement from the customer [\#645](https://github.com/mailchimp/mc-magento2/issues/645)
- Not send the carts until the store is completely synced [\#636](https://github.com/mailchimp/mc-magento2/issues/636)
- Defer the load of the mailchimp js [\#630](https://github.com/mailchimp/mc-magento2/issues/630)
- No first and lastname when the order is from a guest [\#609](https://github.com/mailchimp/mc-magento2/issues/609)
- Subscriber not sent if country state is empty. [\#593](https://github.com/mailchimp/mc-magento2/issues/593)
- Ecommerce cronjob stuck on customers with no address \(error occurs\) [\#400](https://github.com/mailchimp/mc-magento2/issues/400)


## [1.3.33](https://github.com/mailchimp/mc-magento2/tree/1.3.33)

[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/1.0.32...1.3.33)

**Implemented enhancements:**

- Change all mentions from MailChimp to Mailchimp and change the menu icon to the new one [\#565](https://github.com/mailchimp/mc-magento2/issues/565)
- Add possibility to send the product's price including taxes [\#532](https://github.com/mailchimp/mc-magento2/issues/532)
- Sync performance in large stores [\#502](https://github.com/mailchimp/mc-magento2/issues/502)
- Clean the table mailchimp\_webhook\_request [\#486](https://github.com/mailchimp/mc-magento2/issues/486)
- Add option to not send Promo Codes and Promo Rules [\#481](https://github.com/mailchimp/mc-magento2/issues/481)
- Ask for confirmation when removing mailchimp store [\#480](https://github.com/mailchimp/mc-magento2/issues/480)
- add magento 2.3 compatibility [\#494](https://github.com/mailchimp/mc-magento2/pull/494) ([gonzaloebiz](https://github.com/gonzaloebiz))

**Fixed bugs:**

- Spelling error in order status sent to mailchimp [\#574](https://github.com/mailchimp/mc-magento2/issues/574)
- Error during sync: "A campaign with the provided ID does not exist in the account for this list." [\#561](https://github.com/mailchimp/mc-magento2/issues/561)
- No campaign assigned to orders [\#554](https://github.com/mailchimp/mc-magento2/issues/554)
- Missing Customer Fields Mapping [\#553](https://github.com/mailchimp/mc-magento2/issues/553)
- Customers generate entries in the mailchimp\_sycn\_ecommerce with related\_id = null [\#541](https://github.com/mailchimp/mc-magento2/issues/541)
- Re sync the parent product when modifiy a child one [\#537](https://github.com/mailchimp/mc-magento2/issues/537)
- Could not resolve host: xx.api.mailchimp.com [\#523](https://github.com/mailchimp/mc-magento2/issues/523)
- Incorrect price in configurable product [\#513](https://github.com/mailchimp/mc-magento2/issues/513)
- No timezone saved when create a new Mailchimp store [\#512](https://github.com/mailchimp/mc-magento2/issues/512)
- Cart not updated in a Abandoned Cart Series [\#498](https://github.com/mailchimp/mc-magento2/issues/498)
- "Unable to unserialize value " when run the ecommerce cron process [\#473](https://github.com/mailchimp/mc-magento2/issues/473)
- multi-site Customer Fields Mapping not syncing correctly [\#471](https://github.com/mailchimp/mc-magento2/issues/471)
- Previously unsubscribed guest/customer is not resubscribed when selecting groups on success page [\#365](https://github.com/mailchimp/mc-magento2/issues/365)

## [1.0.31](https://github.com/mailchimp/mc-magento2/tree/1.0.31)

[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/1.0.30...1.0.31)

**Implemented enhancements:**

- Add a combo in the Customer Fields Mapping with the MailChimp defined tags [\#423](https://github.com/mailchimp/mc-magento2/issues/423)

**Fixed bugs:**

- Error of serialization when processing webhook data [\#455](https://github.com/mailchimp/mc-magento2/issues/455)
- Don't use serialize function directly [\#451](https://github.com/mailchimp/mc-magento2/issues/451)
- Error when a product has SKU = null [\#448](https://github.com/mailchimp/mc-magento2/issues/448)
- Send the product id in the order when is a configurable [\#445](https://github.com/mailchimp/mc-magento2/issues/445)
- main.CRITICAL: API Key Missing for Api Call: https://usxx.api.mailchimp.com/3.0/lists//merge-fields - Your request did not include an API key. [\#442](https://github.com/mailchimp/mc-magento2/issues/442)
- Wrong parent id in the cart [\#432](https://github.com/mailchimp/mc-magento2/issues/432)
- Abandoned cart email queue in Mailchimp dashboard not getting reset on placing the order [\#431](https://github.com/mailchimp/mc-magento2/issues/431)
- Collissions with mailchimp cookies [\#429](https://github.com/mailchimp/mc-magento2/issues/429)
- Subscriber which was added in MailChimp doesn't have storeId in Magento2 [\#427](https://github.com/mailchimp/mc-magento2/issues/427)
- Product Image does not show on abandoned cart email template / order details  [\#425](https://github.com/mailchimp/mc-magento2/issues/425)
- Total orders\_count and total\_spent sent incorrectly in order [\#420](https://github.com/mailchimp/mc-magento2/issues/420)
- NULL price when special price is not set, but special price dates are set  [\#416](https://github.com/mailchimp/mc-magento2/issues/416)
- field \[operations.item:2\] : Schema describes object, array found instead [\#409](https://github.com/mailchimp/mc-magento2/issues/409)
- Empty data in the batch json for custom products types [\#406](https://github.com/mailchimp/mc-magento2/issues/406)
- After syncing data with MailChimp the wrong products are show for my stores [\#404](https://github.com/mailchimp/mc-magento2/issues/404)
- Fix unique type validation in di.xml [\#450](https://github.com/mailchimp/mc-magento2/pull/450) ([ihor-sviziev](https://github.com/ihor-sviziev))

## [1.0.30](https://github.com/mailchimp/mc-magento2/tree/1.0.30) (2018-09-18)
[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/1.0.29...1.0.30)

**Implemented enhancements:**

- Adding extra logging on import parts of the Cronjob [\#393](https://github.com/mailchimp/mc-magento2/issues/393)
- Add an option to choose between send MailChimp or Magento mails [\#372](https://github.com/mailchimp/mc-magento2/issues/372)
- Log batch totals for each run [\#361](https://github.com/mailchimp/mc-magento2/issues/361)
-  Add debug information [\#359](https://github.com/mailchimp/mc-magento2/issues/359)
- High CPU load when API not available [\#325](https://github.com/mailchimp/mc-magento2/issues/325)

**Fixed bugs:**

- MailChimp breaks order processing when it's done through CLI [\#378](https://github.com/mailchimp/mc-magento2/issues/378)
- Disabled in Admin Panel Mailchimp block Magento default newsletter flow. [\#339](https://github.com/mailchimp/mc-magento2/issues/339)
- Special prices management in Magento Enterprise [\#391](https://github.com/mailchimp/mc-magento2/issues/391)
- Failed to open stream: No such file or directory [\#388](https://github.com/mailchimp/mc-magento2/issues/388)
- Promo rules are not updated [\#370](https://github.com/mailchimp/mc-magento2/issues/370)
- Error in the configuration when selecting other website than default [\#368](https://github.com/mailchimp/mc-magento2/issues/368)
- Orders not synced when products in the order not already synced [\#366](https://github.com/mailchimp/mc-magento2/issues/366)
- Wrong website set on customer [\#357](https://github.com/mailchimp/mc-magento2/issues/357)
- Issue with coupons for free shipping [\#355](https://github.com/mailchimp/mc-magento2/issues/355)
- Error downloading response from error grid when batch not exist [\#351](https://github.com/mailchimp/mc-magento2/issues/351)
- Unable to set custom Env.php API Credentials  [\#345](https://github.com/mailchimp/mc-magento2/issues/345)
- Webhook processing fails when list id does not match any list configured in Magento [\#337](https://github.com/mailchimp/mc-magento2/issues/337)
- Sending modified products in order or cart [\#335](https://github.com/mailchimp/mc-magento2/issues/335)
- Base table or view not found Magento 2.2.4 [\#321](https://github.com/mailchimp/mc-magento2/issues/321)
- Unknown column 'at\_special\_from\_date\_default.value' in 'on clause' [\#309](https://github.com/mailchimp/mc-magento2/issues/309)

## [1.0.29](https://github.com/mailchimp/mc-magento2/tree/1.0.29) (2018-05-31)
[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/1.0.28...1.0.29)

**Implemented enhancements:**

- Add check before renaming 'address\_address1' table column [\#283](https://github.com/mailchimp/mc-magento2/pull/283) ([rob-aimes](https://github.com/rob-aimes))

**Fixed bugs:**

- No cron\_groups.xml is defined [\#316](https://github.com/mailchimp/mc-magento2/issues/316)
- Wrong url for a generic product of configurable producs [\#313](https://github.com/mailchimp/mc-magento2/issues/313)
- No image url when the product and the parent has no image [\#307](https://github.com/mailchimp/mc-magento2/issues/307)
- web\_hooks error somewhere - first/last name being required [\#302](https://github.com/mailchimp/mc-magento2/issues/302)
- In the mailchimpstore grid not all the apikeys are taken [\#295](https://github.com/mailchimp/mc-magento2/issues/295)
- Error getting interest groups [\#293](https://github.com/mailchimp/mc-magento2/issues/293)
- Multistore with different Mailchimp accounts not saving correctly [\#289](https://github.com/mailchimp/mc-magento2/issues/289)
- Exception is thrown when Promotion is marked for removal [\#280](https://github.com/mailchimp/mc-magento2/issues/280)
- Webhook cronjob fails when updating customer [\#278](https://github.com/mailchimp/mc-magento2/issues/278)
- Cron Ecommerce: cannot create batches data because update existed products in orders or carts [\#277](https://github.com/mailchimp/mc-magento2/issues/277)
- Cancelled or pending orders added to revenue in mailchimp [\#274](https://github.com/mailchimp/mc-magento2/issues/274)
- Bad registers are generated in mailchimp\_sync\_ecommerce table [\#267](https://github.com/mailchimp/mc-magento2/issues/267)
- PHP warning in Helper/Data.php line 340 [\#266](https://github.com/mailchimp/mc-magento2/issues/266)
- Subscriber fields not updated when Ecommerce Data not enabled [\#258](https://github.com/mailchimp/mc-magento2/issues/258)
- The instest groups are not reloaded when the list changes [\#257](https://github.com/mailchimp/mc-magento2/issues/257)
- The user can select non existing group in admin [\#256](https://github.com/mailchimp/mc-magento2/issues/256)
- Don't process stores with no mailchimp store [\#255](https://github.com/mailchimp/mc-magento2/issues/255)
- Error when attempting to edit a customer from the backend [\#240](https://github.com/mailchimp/mc-magento2/issues/240)
- 2.2 Error Importing Configuration [\#223](https://github.com/mailchimp/mc-magento2/issues/223)
- No Abandoned Cart Data Sent [\#220](https://github.com/mailchimp/mc-magento2/issues/220)
- Magento 2.2.1: Changes like "unsubscribe" and "delete" to subscribers in Magento backend aren't synched [\#147](https://github.com/mailchimp/mc-magento2/issues/147)
- Change cron group id to 'mailchimp'. [\#282](https://github.com/mailchimp/mc-magento2/pull/282) ([jhruehl](https://github.com/jhruehl))
- fix decodeArrayFieldValue error [\#265](https://github.com/mailchimp/mc-magento2/pull/265) ([gundamkid](https://github.com/gundamkid))

## [1.0.28](https://github.com/mailchimp/mc-magento2/tree/1.0.28) (2018-03-27)
[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/1.0.27...1.0.28)

**Implemented enhancements:**

- Not necessary mailchimp/script/get requests [\#248](https://github.com/mailchimp/mc-magento2/issues/248)
- Add a button to create the webhooks [\#229](https://github.com/mailchimp/mc-magento2/issues/229)
- Add get Api credentials button using oauth. [\#207](https://github.com/mailchimp/mc-magento2/issues/207)
- Special price management [\#194](https://github.com/mailchimp/mc-magento2/issues/194)
- Use a checkbox on Checkout to determine Opt-in status. [\#36](https://github.com/mailchimp/mc-magento2/issues/36)

**Fixed bugs:**

- Wrong product marked as modified in ecommerce table [\#253](https://github.com/mailchimp/mc-magento2/issues/253)
- Don't delete the batch\_id when modify a register [\#246](https://github.com/mailchimp/mc-magento2/issues/246)
- Invalid argument supplied for foreach\(\) [\#243](https://github.com/mailchimp/mc-magento2/issues/243)
- Missing argument on call to \_updateSyncData\(\) [\#241](https://github.com/mailchimp/mc-magento2/issues/241)
- MailChimp js file loaded each time the page loads [\#232](https://github.com/mailchimp/mc-magento2/issues/232)
- Mark non existing batchs as canceled [\#216](https://github.com/mailchimp/mc-magento2/issues/216)
- Modified carts are not re synced [\#212](https://github.com/mailchimp/mc-magento2/issues/212)
- Try to get result for not existing batch [\#210](https://github.com/mailchimp/mc-magento2/issues/210)
- Wrong error management [\#204](https://github.com/mailchimp/mc-magento2/issues/204)
- When modify a simple product, the variant is empty [\#202](https://github.com/mailchimp/mc-magento2/issues/202)
- Abandoned cart email product price has range starting at $0 when using configurable products [\#197](https://github.com/mailchimp/mc-magento2/issues/197)
- Error due to customer data race condition [\#112](https://github.com/mailchimp/mc-magento2/issues/112)
- Update default.xml [\#180](https://github.com/mailchimp/mc-magento2/pull/180) ([jhruehl](https://github.com/jhruehl))
- Show "Mailchimp" customer tab when the extension is enabled [\#201](https://github.com/mailchimp/mc-magento2/pull/201) ([t-richards](https://github.com/t-richards))

## [1.0.27](https://github.com/mailchimp/mc-magento2/tree/1.0.27) (2018-01-30)
[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/1.0.26...1.0.27)

**Implemented enhancements:**

- Send categories in product vendor attribute [\#129](https://github.com/mailchimp/mc-magento2/issues/129)

**Fixed bugs:**

- Merge Names not synching [\#188](https://github.com/mailchimp/mc-magento2/issues/188)
- Error in ebizmarts\_ecommerce after upgrading to 1.0.26 [\#186](https://github.com/mailchimp/mc-magento2/issues/186)
- Installation error when the database has a prefix [\#184](https://github.com/mailchimp/mc-magento2/issues/184)

## [1.0.26](https://github.com/mailchimp/mc-magento2/tree/1.0.26) (2018-01-24)
[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/1.0.25...1.0.26)

**Implemented enhancements:**

- Copy suggestions for List Group enhancement [\#173](https://github.com/mailchimp/mc-magento2/issues/173)
- Add support for List Groups [\#122](https://github.com/mailchimp/mc-magento2/issues/122)
- Magento 2.2 compatibility [\#116](https://github.com/mailchimp/mc-magento2/issues/116)
- Add mergevars [\#110](https://github.com/mailchimp/mc-magento2/issues/110)

**Fixed bugs:**

- MailChimp connected sites List Settings syncing seemingly forever [\#66](https://github.com/mailchimp/mc-magento2/issues/66)
- Products are not marked as modified in the sync\_ecommerce table [\#177](https://github.com/mailchimp/mc-magento2/issues/177)
- Child product update when parent has not been sent yet [\#160](https://github.com/mailchimp/mc-magento2/issues/160)
- Guest Abandoned Carts failing to load when accessing from automation. [\#153](https://github.com/mailchimp/mc-magento2/issues/153)
- Guest Abandoned Carts not associating email address at checkout [\#152](https://github.com/mailchimp/mc-magento2/issues/152)
- Sync only works, if eCommerce is enabled [\#150](https://github.com/mailchimp/mc-magento2/issues/150)
- Intallation error in EE when the database is already splitted [\#149](https://github.com/mailchimp/mc-magento2/issues/149)
- Compatibility with Magento Enterprise Edition 2.1.x [\#144](https://github.com/mailchimp/mc-magento2/issues/144)
- Send duplicates promo codes [\#121](https://github.com/mailchimp/mc-magento2/issues/121)
- Mark customer as modified when any data was modified [\#118](https://github.com/mailchimp/mc-magento2/issues/118)
- Error when the webhook is created [\#117](https://github.com/mailchimp/mc-magento2/issues/117)
- Exception when running cron [\#114](https://github.com/mailchimp/mc-magento2/issues/114)
- Cron error "Requested country is not available." [\#58](https://github.com/mailchimp/mc-magento2/issues/58)
- Fix for broken admin grid in production [\#176](https://github.com/mailchimp/mc-magento2/pull/176) ([duckchip](https://github.com/duckchip))
- Module Dependancy [\#126](https://github.com/mailchimp/mc-magento2/pull/126) ([valguss](https://github.com/valguss))

## [1.0.25](https://github.com/mailchimp/mc-magento2/tree/1.0.25) (2017-11-06)
[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/1.0.24...1.0.25)

**Implemented enhancements:**

- Add support for Promo Rules and Promo Codes [\#100](https://github.com/mailchimp/mc-magento2/issues/100)
- Total subscribers in admin display the total subscriber of the account [\#94](https://github.com/mailchimp/mc-magento2/issues/94)
- Performance cron ebizmarts\_ecommerce [\#93](https://github.com/mailchimp/mc-magento2/issues/93)

**Fixed bugs:**

- The cart url for abandoned cart not work [\#111](https://github.com/mailchimp/mc-magento2/issues/111)
- Store is always syncing [\#97](https://github.com/mailchimp/mc-magento2/issues/97)
- Module doesn't install if database uses a prefix [\#95](https://github.com/mailchimp/mc-magento2/issues/95)

## [1.0.24](https://github.com/mailchimp/mc-magento2/tree/1.0.24) (2017-09-18)
[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/1.0.23...1.0.24)

**Implemented enhancements:**

- Major Admin Order Grid Slowdown [\#88](https://github.com/mailchimp/mc-magento2/issues/88)

**Fixed bugs:**

- Error installation when use split database [\#85](https://github.com/mailchimp/mc-magento2/issues/85)
- Incorrect cart url [\#84](https://github.com/mailchimp/mc-magento2/issues/84)
- Incorrect image url [\#82](https://github.com/mailchimp/mc-magento2/issues/82)
- Change $this-\>\_helper-\>\_\_\(\) to \_\_\(\) [\#80](https://github.com/mailchimp/mc-magento2/pull/80) ([rikardwissing](https://github.com/rikardwissing))

## [1.0.23](https://github.com/mailchimp/mc-magento2/tree/1.0.23) (2017-09-01)
[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/1.0.22...1.0.23)

**Fixed bugs:**

- Guest subscribers issue - STOREID is null [\#75](https://github.com/mailchimp/mc-magento2/issues/75)
- Website scope always taking list from default configuration [\#68](https://github.com/mailchimp/mc-magento2/issues/68)
- Requested product doesn't exist [\#67](https://github.com/mailchimp/mc-magento2/issues/67)
- Bad ajax call [\#65](https://github.com/mailchimp/mc-magento2/issues/65)
- Resubscribing a customer from Magento throws a 500 error due to Fatal Uncaught Error: "Call to a member function getStreetLine\(\) on string" [\#62](https://github.com/mailchimp/mc-magento2/issues/62)
- Display appropriate thumbnails for items [\#43](https://github.com/mailchimp/mc-magento2/issues/43)
- New customers are not added to MailChimp [\#42](https://github.com/mailchimp/mc-magento2/issues/42)
- remove the use of data helper from InstallSchema [\#70](https://github.com/mailchimp/mc-magento2/pull/70) ([BlackIkeEagle](https://github.com/BlackIkeEagle))

## [1.0.22](https://github.com/mailchimp/mc-magento2/tree/1.0.22) (2017-07-26)
[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/1.0.21...1.0.22)

## [1.0.21](https://github.com/mailchimp/mc-magento2/tree/1.0.21) (2017-07-14)
[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/1.0.20...1.0.21)

## [1.0.20](https://github.com/mailchimp/mc-magento2/tree/1.0.20) (2017-07-12)
[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/1.0.19...1.0.20)

## [1.0.19](https://github.com/mailchimp/mc-magento2/tree/1.0.19) (2017-07-12)
[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/1.0.18...1.0.19)

## [1.0.18](https://github.com/mailchimp/mc-magento2/tree/1.0.18) (2017-06-29)
[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/1.0.17...1.0.18)

**Implemented enhancements:**

- Add a commit call when use a connection directly [\#53](https://github.com/mailchimp/mc-magento2/issues/53)

**Fixed bugs:**

- Reset the errors when no more mailchimp store are connected [\#54](https://github.com/mailchimp/mc-magento2/issues/54)

## [1.0.17](https://github.com/mailchimp/mc-magento2/tree/1.0.17) (2017-06-21)
[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/1.0.16...1.0.17)

**Fixed bugs:**

- Error in mc.js when change the mailchimp store [\#51](https://github.com/mailchimp/mc-magento2/issues/51)
- Prevent sending customers to other store views even when they belong to the same website [\#48](https://github.com/mailchimp/mc-magento2/issues/48)

## [1.0.16](https://github.com/mailchimp/mc-magento2/tree/1.0.16) (2017-06-19)
[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/1.0.15...1.0.16)

**Implemented enhancements:**

- Limit the process of the webhooks [\#47](https://github.com/mailchimp/mc-magento2/issues/47)

**Fixed bugs:**

- Invalid product url on simple products not visible [\#49](https://github.com/mailchimp/mc-magento2/issues/49)

## [1.0.15](https://github.com/mailchimp/mc-magento2/tree/1.0.15) (2017-06-05)
[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/1.0.14...1.0.15)

**Implemented enhancements:**

- List MC account and List  [\#22](https://github.com/mailchimp/mc-magento2/issues/22)
- Add the download response link to error grid [\#8](https://github.com/mailchimp/mc-magento2/issues/8)
- Process the webhooks in a separate cron process [\#46](https://github.com/mailchimp/mc-magento2/issues/46)
- Show the list in the configuration page [\#41](https://github.com/mailchimp/mc-magento2/issues/41)
- Add actions to webhooks [\#40](https://github.com/mailchimp/mc-magento2/issues/40)
- Add webhooks [\#39](https://github.com/mailchimp/mc-magento2/issues/39)
- Request: Move MailChimp Store above Account Details on the Configuration page [\#31](https://github.com/mailchimp/mc-magento2/issues/31)
- Autoselect store when only one exists [\#28](https://github.com/mailchimp/mc-magento2/issues/28)
- Change the configuration to use jquery and ajax [\#27](https://github.com/mailchimp/mc-magento2/issues/27)
- Installation of MC.js pixel [\#18](https://github.com/mailchimp/mc-magento2/issues/18)

**Fixed bugs:**

- Ecomm Data uploaded to MailChimp should display if reselecting a connected store. [\#32](https://github.com/mailchimp/mc-magento2/issues/32)
- Account no longer syncing [\#26](https://github.com/mailchimp/mc-magento2/issues/26)
- Multiple stores not showing in Configuration dropdown [\#25](https://github.com/mailchimp/mc-magento2/issues/25)
- MC Account information displayed in Configuration does not change when API key is toggled. [\#24](https://github.com/mailchimp/mc-magento2/issues/24)
- Remove old warning message on Configuration [\#23](https://github.com/mailchimp/mc-magento2/issues/23)
- In the MailChimp Store, the street is not saved [\#21](https://github.com/mailchimp/mc-magento2/issues/21)
- Pull all lists for dropdown when creating a store [\#20](https://github.com/mailchimp/mc-magento2/issues/20)
- Use "MailChimp" instead of "Mailchimp" [\#19](https://github.com/mailchimp/mc-magento2/issues/19)
- Change the order \# when sync [\#45](https://github.com/mailchimp/mc-magento2/issues/45)
- Not mark the already synced element like errors [\#44](https://github.com/mailchimp/mc-magento2/issues/44)
- Avoid error when for some reason the process cancel [\#38](https://github.com/mailchimp/mc-magento2/issues/38)
- Review the Customer process [\#37](https://github.com/mailchimp/mc-magento2/issues/37)
- Problem when receive the response of batch [\#35](https://github.com/mailchimp/mc-magento2/issues/35)
- Add ACL permissions [\#34](https://github.com/mailchimp/mc-magento2/issues/34)
- Sorting MailChimp Stores grid by email more than once causes display issues [\#33](https://github.com/mailchimp/mc-magento2/issues/33)
- Enable not saving on a MailChimp store level [\#29](https://github.com/mailchimp/mc-magento2/issues/29)
- Invalid product image url when the product not have any image [\#17](https://github.com/mailchimp/mc-magento2/issues/17)
- Newly added products not synced. [\#13](https://github.com/mailchimp/mc-magento2/issues/13)
- Store information not passing to MailChimp [\#12](https://github.com/mailchimp/mc-magento2/issues/12)
- Purchases made via campaign not attributed to the campaign [\#11](https://github.com/mailchimp/mc-magento2/issues/11)
- APIKey management and store creation [\#10](https://github.com/mailchimp/mc-magento2/issues/10)

## [1.0.14](https://github.com/mailchimp/mc-magento2/tree/1.0.14) (2017-05-04)
[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/1.0.9...1.0.14)

## [1.0.9](https://github.com/mailchimp/mc-magento2/tree/1.0.9) (2017-05-03)
[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/1.0.8...1.0.9)

## [1.0.8](https://github.com/mailchimp/mc-magento2/tree/1.0.8) (2017-05-03)
[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/1.0.7...1.0.8)

## [1.0.7](https://github.com/mailchimp/mc-magento2/tree/1.0.7) (2017-05-02)
[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/1.0.6...1.0.7)

## [1.0.6](https://github.com/mailchimp/mc-magento2/tree/1.0.6) (2017-04-24)
[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/1.0.5...1.0.6)

## [1.0.5](https://github.com/mailchimp/mc-magento2/tree/1.0.5) (2017-04-21)
[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/1.0.4...1.0.5)

## [1.0.4](https://github.com/mailchimp/mc-magento2/tree/1.0.4) (2017-03-22)
[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/1.0.3...1.0.4)

**Fixed bugs:**

- The error grid don't paginate [\#9](https://github.com/mailchimp/mc-magento2/issues/9)
- Add the mailchimp\_store\_id to all auxiliar tables [\#7](https://github.com/mailchimp/mc-magento2/issues/7)
- The reset errors button not work [\#6](https://github.com/mailchimp/mc-magento2/issues/6)
- Error in mailchimp\_errors table [\#5](https://github.com/mailchimp/mc-magento2/issues/5)
- Products not syncing [\#3](https://github.com/mailchimp/mc-magento2/issues/3)

## [1.0.3](https://github.com/mailchimp/mc-magento2/tree/1.0.3) (2017-03-18)
[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/1.0.2...1.0.3)

**Fixed bugs:**

- Clean error don't work [\#4](https://github.com/mailchimp/mc-magento2/issues/4)

## [1.0.2](https://github.com/mailchimp/mc-magento2/tree/1.0.2) (2017-03-17)
[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/1.0.1...1.0.2)

## [1.0.1](https://github.com/mailchimp/mc-magento2/tree/1.0.1) (2017-03-16)
[Full Changelog](https://github.com/mailchimp/mc-magento2/compare/1.0.0...1.0.1)

## [1.0.0](https://github.com/mailchimp/mc-magento2/tree/1.0.0) (2017-03-16)


\* *This Change Log was automatically generated by [github_changelog_generator](https://github.com/skywinder/Github-Changelog-Generator)*
