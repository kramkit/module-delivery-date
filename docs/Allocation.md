# Batch recovery allocation

Batch recovery looks for capacity between the first requested destination date and the last requested destination date, including both dates. The destination range follows the source date. Each order keeps its shipping method, route, customer group, and item restrictions. The store's calendar applies lead times, cutoffs, blackouts, and special-date schedules.

Every proposed move consumes a daily stop and, for a timed delivery, a stop in its destination window. When the fleet has workload limits, the preview also counts the order's measured mass and handling minutes against the applicable day and window limits. Existing bookings consume the same shared capacity. If a related booking lacks a measurement, the applicable workload-limited day or window must be reviewed before it can take more orders.

The allocator starts with the orders that have the fewest feasible options, using earlier dates and times within each order's options. The original-window preference puts dates offering the original window first, including a date-only delivery when offered by the calendar. If the first pass cannot place all orders, a bounded search can rearrange earlier assignments to fit more orders. The search examines up to 50,000 candidate placements. It can leave orders unresolved and does not guarantee the fewest possible changes of window.

- **No availability** means the order's calendar and service restrictions offer no destination in the range.
- **Capacity** means capacity prevented placement within the chosen range.
- **Search limit** means the allocator reached its search budget before resolving the order.

Use these results to review the proposed destinations. A partial result is a preview only. Batch recovery commits a complete plan after rechecking order eligibility and live capacity.
