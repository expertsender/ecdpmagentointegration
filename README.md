# ECDP Integration for Magento

## Overview

The **ECDP Integration for Magento** allows you to seamlessly connect your Magento store with the ECDP marketing automation platform. ECDP offers a comprehensive suite of tools to optimize marketing efforts, personalize customer interactions, and drive sales growth.

## Installation & Configuration

1. **Install the Extension**
   - Upload the extension package via Magento's Component Manager or manually via FTP.
   - Run the necessary Magento commands to enable the extension.

2. **Configure General Settings**
   - Navigate to Admin Panel -> Expertsender -> General Settings -> General Configuration.
   - Enter API Key, Tracking Code, and Website ID.
   - Enable or disable API Logging.

3. **Set Up Data Preferences**
   - Choose whether to use the billing or shipping address for customer phone numbers under Data Customers.

4. **Configure Consent Forms**
   - Go to Admin Panel -> Expertsender -> Form Settings.
   - Customize text displayed before consents.
   - Choose between Single Opt-In or Double Opt-In for each form.

5. **Map Attributes and Statuses**
   - Feature Mapping: Admin Panel -> Expertsender -> Feature Mappings -> Create.
     - Map Magento attributes to ECDP features for users, products, or orders.
   - Order Status Mapping: Admin Panel -> Expertsender -> Order Status Mappings -> Create.
     - Map Magento order statuses to ECDP statuses.

6. **Manage Consents**
   - Create Consents: Admin Panel -> Expertsender -> Consents -> Create.
     - Define consents for forms like Registration, Profile Edit, Checkout, and Newsletter.


## Compatibility

| Module | Magento | PHP | Distribution |
| --- | --- | --- | --- |
| 1.1.x | 2.4.8+ (tested on 2.4.8 and 2.4.9) | 8.3–8.5 | GitHub release (`main`) + Packagist + Magento Marketplace |
| 1.0.8+ | 2.2–2.4.7 | 7.1+ | GitHub release (`1.0.x`) + Packagist (no Marketplace) |

Both lines send the same data and behave the same way; they differ only in the Magento and PHP
versions they install on.

## Order synchronisation

Every order save queues one "order sync" task per order. The `endora_expertsender` cron group
sends the full order (including its status, mapped in Order Status Mappings) with one
`POST /orders` request.

- An order whose Magento status has no ECDP mapping for its store is **never sent**; the task
  is dropped with an error log entry (see "Errors and logging"). Add the mapping, then
  re-synchronise the affected range.
- The module stores a hash of the last order data ECDP accepted
  (`endora_expertsender_order_sync_hashes`). Saving an order whose data did not change sends
  nothing.
- **Hash drift.** The hash covers the exact data sent. A change that alters the data of many
  orders at once (a module upgrade that changes the payload format, a new feature mapping, a
  renamed product attribute, a changed API key or a different ECDP account) makes those orders
  differ from their stored hash, so each of them is sent again (`AddOrReplace`) on its next
  save. This is expected and harmless.

## Re-synchronising order history

```
bin/magento expertsender:orders:resync --from=YYYY-MM-DD[ "HH:MM:SS"] --to=YYYY-MM-DD[ "HH:MM:SS"] \
    [--store=<id|code>] [--dry-run] [--force]
```

- `--from`, `--to` (required): inclusive range of the order creation date, in each store's
  time zone (`general/locale/timezone`). A date-only `--to` covers the whole day.
- `--store`: one store by id or code. Without it, all stores.
- `--dry-run`: prints the counts and queues nothing.
- `--force`: queued orders are sent with `AddOrReplace` even if their stored hash is equal.
  It does not send orders whose status has no mapping. Over a wide range this re-sends **every**
  matching order: one ECDP request per order, spread over the following cron runs. Check the
  count with `--dry-run` first, prefer narrow ranges, and expect extra load on the shop and on
  the ECDP API rate limits.

The command only queues tasks; the cron sends them. It prints, per store, how many orders are
(or would be) queued and how many are skipped because their status has no mapping, then the
orders skipped because their store no longer exists, then the totals. Invalid dates, `--from`
after `--to` or an unknown store exit with code 1 and queue nothing.

Examples:

```
bin/magento expertsender:orders:resync --from=2026-01-01 --to=2026-01-31 --dry-run
bin/magento expertsender:orders:resync --from=2026-01-01 --to=2026-01-31 --store=default
bin/magento expertsender:orders:resync --from="2026-01-15 08:00:00" --to="2026-01-15 12:00:00" --force
```

## Errors and logging

- Failures are written to Magento's default log, `var/log/system.log`, with the message prefix
  `ExpertSender ECDP`. Each entry carries the task, the entity (order id and increment id, or
  customer id / guest email), the store, the attempt count, the HTTP status and the full
  ECDP response body.
- A temporary failure (network error, timeout, HTTP 5xx, 429, 401) is retried on the next cron
  runs and logged as a `warning` with the `[retry]` marker. After the configured maximum
  attempts (Admin → Expertsender → General Settings → Cron Configuration, "Order/Customer
  synchronization max attempts", default 5) the task is removed and logged once as an `error`
  with the `[abandoned]` marker.
- A permanent failure (HTTP 400 or 413, missing status mapping, deleted order or customer,
  data that cannot be built) is not retried: the task is removed and logged once as an `error`
  with the `[abandoned]` marker.
- Find dropped work with `grep 'ExpertSender ECDP \[abandoned\]' var/log/system.log`, fix the
  cause and re-synchronise the range with the command above.
- A TLS certificate failure when calling `api.ecdp.app` (for example an outdated CA bundle in
  an old PHP image) is a temporary failure: it is logged as a `[retry]` warning with
  `transport_error` and the task is kept. Keep the server's CA certificates up to date.
- The "API Logging" setting writes every request and response to
  `var/log/expertsender/api.log`. It is a separate debug log, independent of the error entries
  above, which are always written. Keep it off in production; turn it on only while diagnosing.
- **Personal data in logs.** By design, error entries keep the full ECDP response and the
  entity identifiers (for guests, the e-mail address), and the API debug log holds complete
  requests (names, e-mail addresses, phone numbers, order contents). Rotate and retain
  `var/log` according to the shop's data-retention policy, and make sure `var/log` is never
  reachable from the web.

## Upgrading to 1.1.0 / 1.0.8

`bin/magento setup:upgrade` (in maintenance mode) converts the queue: old `order_add`,
`order_update` and `order_status_update` tasks become one `order_sync` task per order, duplicate
customer tasks are merged, and a unique key on `(task, object_id)` is added. The `task` column
is shortened to 64 characters. Before upgrading, check that no value is longer:

```sql
SELECT MAX(CHAR_LENGTH(task)) FROM endora_expertsender_tasks;
```

After the upgrade, each queued order is sent once with its full data; orders already in ECDP
are replaced (`Add`, then `AddOrReplace`).

Run `setup:upgrade` for this release in maintenance mode (`bin/magento maintenance:enable`) and
with cron stopped (disable the system crontab entry for `bin/magento cron:run` and wait for running
jobs to finish). Order saves or a queue run during the conversion can otherwise race the new
unique key; the migration deduplicates once more and retries once, but a busy shop can still make
the upgrade fail (re-running `setup:upgrade` completes it). The conversion runs in one
transaction; a large task backlog makes it, and the first cron runs after it, take longer.
Re-enable cron and leave maintenance mode afterwards.

**Upgrading from 1.0.8** (after moving the shop to Magento 2.4.8+): the database is already
migrated, so the `HardenTaskQueue` schema patch runs as a no-op (it finds no legacy rows and the
unique key in place). The `CreateDefaultOrderMappings` data patch runs for the first time; it
does nothing when order status mappings exist, but if the mapping table is empty it creates the
default mappings for every store. Review Order Status Mappings after the upgrade.

Both lines use the same database schema version, `setup_version` 1.0.5 (1.1.0 through
declarative schema and a schema patch, 1.0.8 through `UpgradeSchema`), so a shop can move from
1.0.8 to 1.1.x when it upgrades Magento.

### Changes in 1.1.0 for integrators

Code that extends the module (DI preferences, plugins, subclasses) must be checked against
these changes.

Removed:

- `ExpertSender\Ecdp\Model\Api\Dto\Order\Status`
- `Model\Api\OrderApi::updateOrderStatus()` and `OrderApi::replaceOrder()`
- `Service\DataConverter::orderToStatusDto()` and the protected `DataConverter::getOrderStatus()`
- `Service\OrderService::sendNewOrder()`, `sendOrderUpdate()`, `sendOrderStatusUpdate()`,
  `getOrderStatusDto()` and `getOrderDto()`

Deprecated (still working, now queue an `order_sync` task):
`Service\TaskService::createOrderAddTask()`, `createOrderUpdateTask()`,
`createOrderStatusUpdateTask()` and the `TaskInterface::TASK_ORDER_ADD`, `TASK_ORDER_UPDATE`,
`TASK_ORDER_STATUS_UPDATE` constants. Use `TaskService::createOrderSyncTask()`.

Changed constructors:

| Class | 1.1.0 constructor |
| --- | --- |
| `Service\TaskService` | `ConsentRepositoryInterface`, `LoggerInterface`, `StoreManagerInterface`, `Model\ResourceModel\Task` (task factory and repository removed) |
| `Service\OrderService` | adds `OrderPayloadBuilder`, `Model\ResourceModel\OrderSyncHash`, `Service\Queue\FailureClassifier`, `LoggerInterface`, `Model\Config` |
| `Service\CustomerService` | adds `Service\Queue\FailureClassifier`, `LoggerInterface` |
| `Model\Api\OrderApi` | adds `Service\OrderPayloadBuilder` |
| `Model\ResourceModel\Task` | adds `Service\Queue\CustomDataMerger`, `LoggerInterface` |
| `Cron\OrderSync`, `Cron\CustomerSync` | `Service\Queue\TaskQueueRunner`, the order/customer service, `Model\Config` |

Changed signatures: `DataConverter::orderToDto()` takes an optional resolved ECDP status and
throws `Exception\PermanentSyncException` for an unmapped status; `OrderApi::postOrderData()`
sends a built order element (`addOrder()` and `addOrReplaceOrder()` delegate to it). Failures surface as `Exception\SyncException` subclasses
(`PermanentSyncException`, `TransientSyncException`, `TransportException`).

### Rollback

> These steps follow the release design but were not executed during release testing; try
> them on a staging copy first.

1. Install the previous module version.
2. Reset the module's DB version, otherwise Magento reports "database version higher than code
   version":

   ```sql
   UPDATE setup_module SET schema_version='1.0.4', data_version='1.0.4' WHERE module='ExpertSender_Ecdp';
   ```

3. 1.1.0 only: let a later upgrade run the queue migration again, and drop the unique key,
   which the old code does not expect:

   ```sql
   DELETE FROM patch_list WHERE patch_name LIKE '%HardenTaskQueue';
   ALTER TABLE endora_expertsender_tasks DROP INDEX ENDORA_EXPERTSENDER_TASKS_TASK_OBJECT_ID;
   ```

4. Run `bin/magento setup:upgrade`.

The extra columns (`version`, `force_send`) and the hash table stay; the old code ignores them.
Queued `order_sync` tasks are ignored by the old cron and can be deleted.

### Housekeeping

A hash row is removed when a queued task finds its order deleted; hash rows of orders deleted
without a later task stay. To clean them up:

```sql
DELETE h FROM endora_expertsender_order_sync_hashes h
LEFT JOIN sales_order o ON o.entity_id = h.order_id
WHERE o.entity_id IS NULL;
```

## Integration Features

- **Easy Configuration**: General settings for API Key, Tracking Codes, and API Logging.
- **Data Synchronization**: Map customer attributes, product features, and order statuses to ECDP.
- **Consent Management**: Single Opt-In (SOI) and Double Opt-In (DOI) options with customizable consent checkboxes.
- **Data Transmission**: Secure data transmission via cron jobs, with a retry mechanism for transmission failures.
  
## ECDP Features & Benefits

- **Enhanced Communication**: Utilize bulk communication channels like Email, SMS, and Web Push to effectively reach your customers.
- **Automated Workflows**: Set up automated workflows triggered by customer actions such as sign-ups, abandoned carts, or order completions.
- **Advanced Segmentation**: Leverage detailed customer data for precise segmentation, enabling targeted marketing campaigns.
- **Personalized On-site Content**: Deliver personalized content using pop-ups, banners, and forms with an intuitive drag-and-drop editor.
- **Powerful Recommendation Engine**: Automatically suggest products based on customer behavior, supporting advanced filters and boosters.
- **Comprehensive Reporting**: Access detailed reports on emails, SMS, and web traffic to inform your marketing strategies.

### Bulk Communication

- **Channels**: 
  - Email
  - SMS
  - Web Push Notifications
- **Automated Workflows**: 
  - **Triggers**: Sign-up, Scheduled, On Date, Custom Event, Abandoned Browse, Abandoned Cart, Add to Cart, Order, Price Drop
- **Templates**: A wide range of pre-built, customizable templates for various marketing automation use cases.
- **Reports**: 
  - Detailed analytics on Email, SMS, and Web Push performance
  - Web Traffic Tracking and Insights
  - Recommendation Engine Report

### On-site Content & Web Traffic Tracking

- **Visitor Tracking**: Track both anonymous and recognized visitors, merging anonymous data with recognized profiles.
- **Form Scraping**: Enhance visitor recognition and subscription rates.
- **Content Tools**: Create pop-ups, banners, and customizable forms using a drag-and-drop editor.

### Customers & Data

- **Segmentation**: Advanced customer segmentation for targeted campaigns.
- **RFM Analysis**: Evaluate customer value based on Recency, Frequency, and Monetary metrics.
- **Discount Codes**: Generate and manage discount codes within campaigns.
- **Recommendation Engine**: Provide personalized product recommendations.
