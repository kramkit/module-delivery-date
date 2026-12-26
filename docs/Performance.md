# Performance and rollout

Use the numbers below to compare the two builds on the same local data. Measure the store's own response times before deciding whether to enable a required delivery date.

## Work done per request

- With no capacity or workload limits, the calendar skips both capacity queries. With limits active it reads one grouped range of committed orders. It reads live holds separately only when holds are enabled.
- Checkout reads the full configured horizon once. Validating a submitted date restricts the capacity read and window calculations to that date. Earlier working days still determine preparation time.
- An estimate checks up to seven dates from the minimum lead. If needed, a second range covers the rest of the horizon. This costs at most two grouped reads per active source. Checkout rechecks availability at submission. The estimate never reserves a stop.
- Product and cart pages omit the estimate script when the widget is unavailable. Availability stays out of full-page cache. The standard checkout still includes integration code when scheduling is disabled. It skips calendar requests and the delivery stylesheet in that state.
- Checkout consolidates address edits with a 250 ms delay and drops superseded responses. Admin requests its first preview on demand and waits 400 ms after relevant edits. Dispatch fetches at most 50 order rows for the displayed page. Daily counts, weekly totals and calendar exports keep their full scope.

## Reference measurement on 26 December 2026

Magento Open Source 2.4.9 ran in developer mode on an Apple M2 with PHP 8.4.18, OPcache, KramKit Core 0.1.0 and local MySQL 8.4.8 with a 256 MiB InnoDB buffer pool. Two store views shared a calendar. The database contained 100,000 additional synthetic order rows with distinct quote IDs. Of these, 91,000 were historical and 9,000 fell within the 90-day horizon. Every eleventh row was canceled. The test added 450 live holds to the existing cart fixture. These rows model capacity queries only.

The weekly schedule opened every day with one lead day, twelve hourly windows from 07:00 to 19:00, 25 stops per window and 160 per day. The test shipment consumed one pound and ten minutes. Weight and service limits were active. Each operation ran five warm-ups and 100 sequential timed calls using the same prepared schedule. A separate query count and a result fingerprint checked each path. The two builds returned matching results. Times include the service and its database reads, excluding Magento bootstrap, quote loading and network time.

| Operation | 0.10.0-beta.1 median / p95 (ms) | 1.0.0 median / p95 (ms) | Grouped reads in 1.0.0 |
| --- | ---: | ---: | ---: |
| Validate a choice 83 days ahead | 2.582 / 2.704 | 0.467 / 1.116 | 2 |
| Earliest date available within the first range | 21.978 / 25.895 | 1.107 / 1.230 | 2 |
| Complete 90-day calendar | 21.917 / 23.812 | 10.912 / 12.065 | 2 |
| Calendar and workload calculation alone | 1.901 / 1.999 | 0.746 / 0.763 | 0 |

The comparison includes the code and index change together. MySQL used an index range scan with `Using index` for the order aggregate. Data distribution matters. In an earlier fixture where all added orders lacked quote IDs, the previous build's calendar p95 reached 74.729 ms with a different plan for excluding converted holds. Keep representative quote IDs, date distribution, states and fleet membership when testing a real database.

## Cached product page

On the separate clean installation, Luma served a simple product through the same loopback setup. Both configurations had the module installed. The store switch controlled scheduling, with an eligible estimate method configured. Each cell below represents 50 sequential full-page cache hits following four warm-up requests. The repeat reversed the order of the two configurations.

| Configuration | First run median / p95 (ms) | Reverse run median / p95 (ms) |
| --- | ---: | ---: |
| Scheduling disabled | 31.01 / 36.84 | 31.41 / 35.56 |
| Scheduling and product estimate enabled | 33.78 / 41.00 | 32.78 / 34.27 |

The enabled page added 12,555 bytes of HTML, approximately 3.9 kB after local gzip compression. Removing repeated whitespace from the country picker saved 32,240 HTML bytes while preserving all 248 code and label pairs. The deferred estimate script is 4,672 bytes before compression. These timings cover the HTML response only. They exclude the separate script, rendering and any estimate requested by the shopper. The p95 difference changed direction on the second run. Use traffic from the target store to assess the impact there.

## Guest cart over HTTP

A separate test used a 25-day calendar, two windows, 15-minute holds and a smaller active fleet. Most future fixture rows belonged to a different pool and the 450 synthetic holds had been removed. Each API received four warm-ups and 50 sequential requests through a single-process PHP loopback server. Both returned the same availability with private responses. The first run coincided with other storefront activity. The slowest response is included below. A quiet repeat used the same cart and service.

| Run | Median (ms) | p95 (ms) | Maximum (ms) |
| --- | ---: | ---: | ---: |
| REST with other page activity | 30.61 | 40.77 | 694.14 |
| GraphQL with other page activity | 38.65 | 56.27 | 73.37 |
| REST quiet repeat | 29.19 | 31.48 | 48.98 |
| GraphQL quiet repeat | 37.66 | 39.54 | 42.82 |

These results describe complete API reads on one machine. They cannot establish production throughput, lock wait times, browser rendering cost or the effect on a busy checkout.

## Installed store comparison

A separate installation used Magento Open Source 2.4.9 in developer mode with nginx, PHP-FPM 8.4, a shared local MySQL service, Luma and the default Hyvä theme. A 28-day schedule had two daily windows, a 15-minute hold and shared limits on stops, weight and handling time. The active guest cart saw 27 bookable days. In two runs of 100 in-process samples, the p95 for complete cart options was 2.651 ms and 6.117 ms. The p95 for validating one day was 1.383 ms and 3.759 ms.

Host contention affected the end-to-end measurements. In three runs of 50 sequential availability requests per API, the REST p95 was 416.96, 454.19 and 313.15 ms. The GraphQL p95 was 413.36, 272.28 and 351.07 ms. In each run the APIs agreed on the calendar and returned the active choice with a private, non-cacheable response. Concurrent workloads elsewhere on the host changed during the runs.

To put the variation in context, each run also alternated 20 standard cart reads with 20 delivery availability reads for the same guest cart, reversing their order on each pair. These are different endpoints. The comparison gives a reference for request overhead and cannot isolate the cost of enabling the module.

| API and run | Standard cart median / p95 (ms) | Delivery availability median / p95 (ms) |
| --- | ---: | ---: |
| REST 1 | 258.22 / 517.11 | 256.46 / 602.34 |
| REST 2 | 250.15 / 487.59 | 241.12 / 397.67 |
| REST 3 | 193.40 / 270.99 | 194.20 / 222.07 |
| GraphQL 1 | 228.06 / 324.48 | 244.39 / 388.75 |
| GraphQL 2 | 223.48 / 289.61 | 246.42 / 405.54 |
| GraphQL 3 | 195.49 / 275.27 | 192.32 / 230.69 |

On the same installation, changing the preview lead from one to two days moved the first available day forward by one day without modifying the saved calendar. Both store views reported the same booked stop. Thirty warm calls in the Admin area gave a median / p95 of 1.983 / 2.810 ms for the draft preview and 4.130 / 9.584 ms for preparing a dispatch day containing one order. A repeat after returning dates to optional gave 1.123 / 2.025 ms and 2.587 / 17.293 ms respectively. These calls exclude HTML rendering and browser work. A separate [busy day check](Verification.md) covers pagination with 91 orders.

A fast calendar calculation alone does not establish a fast checkout. Measure cold and warm requests, page behavior, load and queueing on the target infrastructure.

## Measure a store

On a staging copy, save an eligible shipping method on a synthetic, active, single-address physical cart. From the Magento root, replace `123` with the internal test quote ID. For a Composer installation, use the corresponding path in `vendor/kramkit/module-delivery-date` if the tests are included.

```sh
php app/code/KramKit/DeliveryDate/Test/Integration/MeasureAvailability.php 123 50
```

The read-only command runs three warm-ups per operation and takes 5 to 100 samples, defaulting to 20. It prints the horizon, open day count and median, p95 and maximum in milliseconds. The checkout measurement includes constructing options for the loaded quote. The estimate and single-date checks use a prepared schedule. A fully booked calendar has no single date to measure. Keep bookings stable and avoid cutoff or expiry during a run. Recheck the cart if the earliest date disagrees with the full calendar.

1. Compare the same products, addresses and customer groups with the feature disabled and enabled. Check cached pages, a cold checkout, a full first week and the last free window. Inspect request counts and stale responses after rapid address edits.
2. Replay peak traffic with the actual cache, session and lock backends. Record p95 and maximum request duration, errors, database reads, write time, lock waits and rejected selections. Investigate any overbooking, checkout failure or regression against the store's baseline. The local target for a warm calendar read is under 200 ms at p95.
3. Start with optional scheduling on one method. Keep estimates, reminders and temporary holds off until needed. Check dispatch totals, queue lag, new order times and conversion before expanding.

## Upgrade and rollback

Back up the database and keep the previous code and asset bundle. The 1.0.0 schema replaces the module's `sales_order` store and delivery date index with a covering index that also includes the window, state, mass and minutes. Budget space for the larger index, temporary build space and additional write work, including order state changes. Rehearse on a recent copy and inspect DDL timing and locks. Follow the [installation steps](../README.md) during a maintenance window. Verify schema status and the deployed theme assets before reopening checkout.

If a regression appears, stop new scheduling for the affected service and reconcile existing bookings. For a code rollback from 1.0.0 to 0.10.0-beta.1, the local rehearsal kept the new index in place and restored the previous code with matching caches and assets. Verify an existing order, an active cart and a new checkout. Treat a later index reversal as a separate reviewed schema change. Avoid restoring an old database over orders accepted since the backup.
