# The Database data source

The Database data source reads shipments out of an existing system's database —
typically an on-prem ERP or WMS — and optionally writes tracking back to it. It is
configured entirely through **Integrations → Data Sources**, with the driver set to
**Database (SQL)**.

Everything below is reference material for someone pointing PolyBag at a schema they
did not design. Two things are worth reading before anything else:

- **PolyBag runs your SQL verbatim, on a schedule, against the database you name.**
  The query fields are not a query builder. They are the actual statements. What
  constrains them is [`RawSqlGuard`](#what-the-guard-allows) (statement type) and
  [`max_affected_rows`](#max_affected_rows) (blast radius) — nothing else.
- **The credentials you enter are credentials into someone's production ERP.** Use a
  dedicated least-privilege account. [Database privileges](#database-privileges) has
  verified `GRANT` statements for MySQL and SQL Server.

## Contents

- [Setup](#setup)
- [Queries](#queries)
- [Field mapping](#field-mapping)
- [Operating it](#operating-it)
- [A worked example](#a-worked-example)

---

## Setup

### Drivers and connection fields

Fields live in the **Database Connection** section of the Data Source form. Which ones
appear depends on the driver, because they are not all meaningful for every one.

| Field | Setting key | Applies to | Notes |
| --- | --- | --- | --- |
| Driver | `db_driver` | all | `mysql`, `pgsql`, `sqlsrv`, `sqlite` |
| Host | `db_host` | mysql, pgsql, sqlsrv | Required. Hidden for SQLite. |
| Port | `db_port` | mysql, pgsql, sqlsrv | Defaults to 3306 / 5432 / 1433 when the driver is switched |
| Database | `db_database` | all | For SQLite this is a **file path**, and the field relabels itself accordingly |
| Username | `db_username` | mysql, pgsql, sqlsrv | Required |
| Password | `db_password` | mysql, pgsql, sqlsrv | Stored encrypted — see below |
| Schema | `db_schema` | pgsql only | Sets `search_path`. Blank means `public`. |
| Encrypt Connection | `db_encrypt` | sqlsrv only | Default **on** |
| Trust Server Certificate | `db_trust_server_certificate` | sqlsrv only | Default **off** |

The connection config is assembled in
[`ImportConnectionConfig::build()`](../../app/Services/ShipmentImport/ImportConnectionConfig.php).
Both the import runtime and the form's **Test Connection** action build it there, so the
connection you test is the connection that runs.

`db_port` is only defaulted when it is left empty. Changing the driver in the form
rewrites the port to that driver's default, but a value already saved on an existing
record is honored as written — a source created before multi-driver support may hold
`3306` alongside a non-MySQL driver, and will keep trying 3306 until you change it.

### SQL Server: the first-contact failure

Microsoft's ODBC Driver 18 defaults to `Encrypt=yes`, and an on-prem SQL Server usually
presents a self-signed certificate. The handshake then fails before credentials are ever
checked, which reads as "wrong password" and is not.

Turn **Trust Server Certificate** on for such a server. Leave **Encrypt Connection** on:
trusting the certificate keeps the connection encrypted, it just stops validating who is
on the other end. Turn Encrypt off only for a server that genuinely cannot do TLS —
that sends the ERP's order data, and the login, in the clear.

Prefer installing a real certificate the PolyBag container trusts, and leaving both
toggles at their defaults. Trust-server-certificate is the pragmatic option, not the
correct one.

### When you need the SSH tunnel

PolyBag connects from its container. Enable the tunnel (in the collapsed **SSH Tunnel**
section) when the database is not reachable from there directly — the usual case being a
customer network where the only inbound path is an SSH bastion.

The tunnel is not a substitute for TLS between PolyBag and the database on a network you
already reach. It is for reachability.

| Field | Setting key | Notes |
| --- | --- | --- |
| SSH Host / Port / User | `ssh_host`, `ssh_port`, `ssh_user` | The bastion, not the database server |
| Remote DB Host / Port | `ssh_remote_host`, `ssh_remote_port` | Only if the database is on a *different* host than the bastion. Blank falls back to the Host/Port above. |
| SSH Host Key | `ssh_host_key` | Required. See below. |
| SSH Public Key | — | Read-only. PolyBag's own key, to install on the bastion. |

**Host key.** `StrictHostKeyChecking=yes` is always on, and there is no first-use
trust-on-connect. You must paste the bastion's host key or the tunnel will not open.
Get it by running, from anywhere that can reach the bastion:

```bash
ssh-keyscan -t ed25519 bastion.example.com
```

Paste the output line **as-is**. The hostname at the start of that line has to match the
**SSH Host** field exactly — `bastion.example.com` and `10.0.0.5` are different entries
even when they are the same machine.

**PolyBag's key.** Generate it once with `php artisan app:generate-ssh-key`, then copy
the **SSH Public Key** field into `~/.ssh/authorized_keys` on the bastion. The field
already prefixes `restrict,port-forwarding`. Narrow it further on the bastion side:

```
restrict,port-forwarding,permitopen="erp-db.internal:1433" ssh-ed25519 AAAA... polybag
```

That `permitopen` is worth adding. It means a compromised PolyBag can forward to the
database and nothing else on that network.

The tunnel carries imports and the tracking write-back alike. It is opened once per import
run, and once per export batch — a label purchase's single export, or a scheduled
`packages:export` run over its backlog — and torn down after it, and the connection's host
and port are rewritten to the local end for the duration. A tunnel that will not open
fails the export as `SSH tunnel failed: …`, and the export is retried.

### Where the password is stored

`db_password` is one of `DataSource::SECRET_SETTINGS_KEYS`, so it is written to the
**`secret_settings`** column — cast `encrypted:array`, and hidden from serialization —
not to `settings`. Read it with `$dataSource->secret('db_password')`; it will never
appear in `$dataSource->settings`.

In the form the field shows `Configured (leave empty to keep)` once set, and only
overwrites the stored value when you actually type a new one. Leaving it blank on save
is not "clear the password".

The same applies to every other credential on a Data Source (`client_id`,
`client_secret`, `refresh_token`, `oauth_access_token`). None of them are in `.env`, and
nothing migrates a stray plaintext key into place — a credential that is not in the UI
has to be re-entered there.

---

## Queries

There are two ways to read shipments, and the choice is per source.

### Table mode (the simple path)

Leave **Custom Shipments Query** blank. PolyBag then builds
`SELECT * FROM <shipments_table>` with an optional set of equality filters, and reads
items with `SELECT * FROM <shipment_items_table> WHERE shipment_id = <reference>`.

| Setting | Form field | Default |
| --- | --- | --- |
| `shipments_table` | Shipments Table | `shipments` |
| `shipment_items_table` | Items Table | `shipment_items` |
| `filters` | *(no form field)* | none |

`filters` is a map of column → value, or column → list of values (rendered as `IN`). It
has no form field, so it is settable only by writing `settings.filters` directly. In
practice, anything needing a filter needs a custom query soon after, so table mode is
best treated as the path for a purpose-built staging table you control — one whose
columns already carry PolyBag's default names, and which the ERP populates.

Table mode's items lookup hardcodes the column name `shipment_id`. If your items table
keys on anything else, you need a custom items query.

### Custom queries

Filling in **Custom Shipments Query** overrides table mode entirely — `shipments_table`
and `filters` are then ignored.

#### `shipments_query`

One `SELECT`. Each row it returns becomes one candidate shipment. The column names it
returns are matched against the [field mapping](#field-mapping), and anything unmapped is
dropped silently.

A row is **rejected** — recorded as an import error, no shipment written — when any of
these are missing after mapping:

| Internal field | Why |
| --- | --- |
| `shipment_reference` | The key everything else hangs off |
| `source_record_id`, if you map it | A blank one would merge orders, and one filled in later would import the order twice |
| `address1` | Cannot ship without it |
| `city` | Cannot ship without it |

NULL, an empty string and only spaces all count as missing for a mapped `source_record_id`;
it does not fall back to `shipment_reference`. A `source_record_id` or `shipment_reference`
that is longer than 255 characters or not valid UTF-8 also rejects the row. So does an ID
from a floating-point column (`DOUBLE`, `FLOAT`) with 15 digits or more, since the last digits
are lost: select it as `CAST(id AS DECIMAL(20, 0))`.

**Every order needs its own ID.** If two rows in a run have one record ID but a different
reference or client, none of the orders with that ID are imported, and the run reports one
error naming them. A row repeated with the same reference and client is still one order. The
check covers one run: an ID used again in a later run updates the shipment that has it.

**A PostgreSQL `bytea` column imports as text**, in PostgreSQL's own form: `\xdeadbeef`. That
works for an ID, and `WHERE order_id = :shipment_reference` matches a `bytea` column with no
cast. A name or SKU stored as `bytea` shows as hex too, so select it as
`convert_from(name, 'UTF8')`. **Preview Queries** shows the text an import would use.

**A value PolyBag cannot store refuses its order**, on the order or any of its lines: a name
over 255 characters, a `deliver_by` that is not a date, a line `value` of `$12.50` or a
`quantity` of `1,200`. The run reports the order and the column, imports the rest, and does
not mark the refused order exported, so it imports on the next run once the value is fixed.
A shipment already imported stays as it was.

`value`, if present, must be numeric and non-negative or the row is rejected. `currency`,
if present and not blank, must be a three-letter code or the row is rejected.

A row is **accepted with a warning** (imported, `validation_message` set, visible in the
shipment list) for: missing US postal code, malformed US postal code, missing or invalid
US state, missing state where the country requires one, an unparseable phone number, and
an invalid email — which is dropped rather than stored.

Everything else is optional. Country defaults to `US` when absent.

The query gets no bound parameters. It should therefore carry its own "not yet imported"
predicate — see [`mark_exported_query`](#mark_exported_query) for the usual way to make
that predicate mean something.

A run reads the query once, to a temporary file, and then imports its rows 250 at a time, so
memory does not grow with the number of rows. A run takes at most 250,000 rows
(`SHIPMENT_IMPORT_MAX_DATABASE_ROWS`; `0` removes the limit). A query that returns more
fails before anything is written, with a message on the Connection: it has almost always
forgotten its status or date filter and is returning the whole order history.

#### `shipment_items_query`

One `SELECT`, run **once per shipment**, with exactly one parameter available:

```sql
SELECT ... FROM order_lines WHERE order_no = :shipment_reference
```

`:shipment_reference` is **bound**, not interpolated — it is passed to PDO as a
parameter, so the value never becomes part of the statement text and cannot alter it.
Write it bare. Quoting it yourself (`'*:shipment_reference*'`) makes it an ordinary
string literal — PDO's placeholder scan skips quoted text — so the statement ends up with
no placeholder at all and is rejected for having a binding it cannot place
(`HY093` on MySQL). It fails loudly; it does not silently match every row.

Its value is the shipment's resolved source record ID: the mapped `source_record_id`, or
`shipment_reference` if your mapping has no `source_record_id` or the query does not return
its column. With the default mapping,
that is whatever your `id` column returned.

**An ID must keep its spelling.** PolyBag compares record IDs exactly, so `ORD-1` and
`ord-1` are two orders, and an ID that comes back with different case, accents or trailing
spaces imports as a second shipment. Select a column whose value does not change for the
life of the order, and if you trim or re-case it in the query, do it the same way every
time. Systems whose IDs differ only by case are safe to map as they are: Salesforce's
15-character IDs, for example. Pick its 15-character or its 18-character ID and stay with
it, since one order's two forms are two IDs here.

The same applies to `source_item_id` within an order. SKUs are different: they match a
Product ignoring case. If lines of one order share a `source_item_id` but differ in SKU,
quantity, value or transparency, the order is refused: a query that lists a kit's components
or a line's lots needs an ID for each row it returns.

**Every other text value is trimmed.** A fixed-width column (`CHAR(20)`) returns its values
padded with spaces, and a SKU stored with them never matches one typed or scanned at Pack.
You do not need `RTRIM` in the query. IDs are the exception: a padded record ID keeps its
padding, also when it is the `shipment_reference` of a mapping with no `source_record_id`,
so your queries are given back the value your database sent.

**Select a line ID if an order can list one SKU twice**, as `l.id AS source_item_id`.
Without one, lines are matched by product, so an order with two lines of one SKU is refused
rather than shipped short. A line repeated only for its product's barcodes is one line and
still imports.

Item rows are only imported when they resolve to a product, which means **`sku` is
effectively required**. An item row without one is left out: the order still imports, and
the run reports the row if it has a quantity. A row with neither is taken for a comment.
`quantity` defaults to 1. Products are created or updated from item rows automatically unless
`SHIPMENT_IMPORT_AUTO_UPDATE_PRODUCTS=false`.

**Return every line still to ship, every time.** When an order changes, a line the query no
longer returns is removed from the Shipment. Nothing is removed once the Shipment has a
Package, when the query returns no products at all, or when a row has a quantity but no
product, since that row could be the missing line.

Note that this query runs per shipment, not per batch. A shipments query returning 2,000
rows means 2,000 executions of the items query, so it wants an index on the join column.

#### `status_query`

Optional, and what lets PolyBag notice an order cancelled or shipped by something else.
The shipments query cannot: with a `mark_exported_query`, it reads each order once, so a
cancellation that happens later never comes back through it. The status query instead
asks about each shipment PolyBag still has open.

After every import run whose shipments query succeeded, it runs **once per open
shipment** from this source, with `:shipment_reference` bound exactly as in the items
query. A shipment a manager reopened by hand is not asked about: a manager's status
change wins over the source.

It returns these columns, by name, ignoring case. There is no field mapping for it, so
alias them:

| Column | |
| --- | --- |
| `status` | Required. `open`, `shipped` or `cancelled`, ignoring case and surrounding spaces. `void` is accepted for `cancelled` |
| `external_carrier` | Optional. Who shipped it, shown on the shipment |
| `external_tracking_number` | Optional. Shown on the shipment and searchable |

| The query returns | The shipment |
| --- | --- |
| Rows saying `cancelled` | Becomes Cancelled |
| Rows saying `shipped` | Becomes Shipped, with the carrier and tracking number of the first row whose tracking number is not one of PolyBag's Labels, if any |
| Rows saying `shipped`, all with PolyBag's tracking numbers | Stays open |
| Rows saying `open` | Stays open |
| Rows that disagree on `status`, or a value not listed above | Stays open; reported as an import error |
| No row | Stays open |
| An error | Reported as an import error, and no further shipment is asked about this run |

A shipment closed this way records the source as the one that closed it. Nothing can be
bought for a cancelled shipment, a Package already packed for it is kept so it can be
unpacked, and a manager can reopen it. An import never reopens a shipment it closed.

Several rows are fine, so a schema with one row per parcel can list them all. The rule
about PolyBag's own tracking numbers matters because [`export_query`](#export_query)
usually writes PolyBag's tracking number back into the same table this query reads. If a
Label PolyBag bought was voided and the number is still in the row, the shipment stays
open to ship again.

**Translate your own values with `CASE`.** A source whose status column says `new`,
`picking`, `packing`, `shipped`, `delivered` or `cancelled`:

```sql
SELECT CASE s.status
         WHEN 'cancelled' THEN 'cancelled'
         WHEN 'shipped'   THEN 'shipped'
         WHEN 'delivered' THEN 'shipped'
         ELSE 'open'                      -- new, picking, packing
       END             AS status,
       s.carrier       AS external_carrier,
       s.tracking_no   AS external_tracking_number
  FROM shipments s
 WHERE s.order_no = :shipment_reference
```

**A hold is not a cancellation.** Map a hold status to `open`. An import never reopens a
shipment it cancelled, so a hold mapped to `cancelled` leaves the shipment cancelled after
the hold is released, until a manager reopens it.

**It runs once per open shipment, every run.** Index the column it looks up by, and count
it in how long a run takes when choosing a [schedule](#scheduling). Its executions are
audited once per run rather than once each: the query, how many shipments it asked
about, and how many lookups failed.

**A deleted row is not a signal.** A shipment whose row is gone stays open, because an
empty result cannot tell a deleted order from a query that no longer matches it. Two
consequences:

- If your ERP deletes rows, a delete trigger writing the reference to a tombstone table,
  which the status query joins and reports as `cancelled`, turns the deletion into one.
  It needs a DBA willing to add a trigger to the ERP.
- If your ERP deletes a shipment and recreates it under a new ID linked to the same
  order, the old shipment stays open beside the new one, and both can be packed. Where
  one order is never split across shipments, key `shipment_reference` on the order
  number instead, so the recreated row is the same shipment. Otherwise use a tombstone
  table.

#### `mark_exported_query`

Gated by the **Mark Exported After Import** toggle. One `UPDATE` or `INSERT`, run once
per successfully imported shipment, with `:shipment_reference` bound as above.

This is what stops the next run re-reading the same orders, and it only works in concert
with the shipments query: the shipments query filters on the flag, this sets it.

```sql
UPDATE orders SET wms_exported_at = NOW()
 WHERE order_no = :shipment_reference AND wms_exported_at IS NULL
```

It also runs for a shipment that was *skipped* by the [existing-shipment
behavior](#re-importing) — the local record is left alone, but the source record is still
marked so it stops coming back.

If it throws, the shipment is still imported; the failure is recorded as an import error.
So a broken mark-exported query does not lose orders, it re-imports them.

#### `export_query`

Gated by **Write Tracking Back to Source Database**, in the collapsed **Database Export**
section. One `INSERT` or `UPDATE`, run once per shipped package.

Available bound parameters:

| Parameter | Value |
| --- | --- |
| `:tracking_number` | The package's tracking number |
| `:carrier` | Carrier of record |
| `:service` | **Confirmed** service only — never an inferred guess (ADR-0003, decision 7) |
| `:weight` | Package weight |
| `:height`, `:width`, `:length` | Package dimensions |
| `:cost` | What the Label cost |
| `:source_record_id` | The record ID the shipment was imported with: what the items, status and mark-exported queries bind as `:shipment_reference`. Null for a shipment another connection imported |
| `:shipment_reference` | The shipment's order number, trimmed |
| `:fulfillment_order_id` | The shipment's Shopify fulfillment order ID |
| `:amazon_order_id` | The shipment's Amazon order ID |

The last two are read from the shipment's metadata, so they are null for a shipment this
source imported itself — but *not* for one that came from a Shopify or Amazon source,
which is exactly what a **Global Export Destination** receives.

**Match this connection's own orders by `:source_record_id`.** In this query, and only here,
`:shipment_reference` is the order number. The two differ when your mapping has a
`source_record_id`, or when someone edits the reference in PolyBag. Then
`WHERE id = :shipment_reference` finds nothing, or finds another order whose ID happens to be
that number and writes the tracking there.

Only the parameters your query names are bound, so you can use any subset, and a value
your query does not name never reaches your database. To write one under another name, use
it under that name in your SQL. Saving the connection refuses a query that names a
parameter not on this list, and names it; a query saved before that check fails its
export with the same message. Quoted text, comments and `::` casts are not parameters.

Export is dispatched per package after shipping and retried by
`php artisan packages:export --scheduled`, which the scheduler runs every five minutes.
A failure classified as permanent — including a `max_affected_rows` rollback — is not
retried.

Turning on **Global Export Destination** (multi-client installs only) makes this source
the destination for *every* shipped package, including manual shipments that came from no
source at all. `:source_record_id` is null for every shipment this source did not import, since
another connection's ID could match an unrelated row here. Match those by
`:shipment_reference`, or write them with an `INSERT`. For a manual shipment, that is whatever
was typed as its reference, or null. An `UPDATE` that matches only by `:source_record_id`
changes nothing for any shipment this source did not import, and the export still counts as
sent.

### What the guard allows

Every query field is checked by
[`RawSqlGuard`](../../app/Services/ShipmentImport/RawSqlGuard.php), both as a form
validation rule on save and again at execution time.

| Field | Allowed leading keyword |
| --- | --- |
| `shipments_query`, `shipment_items_query`, `status_query` | `SELECT` |
| `mark_exported_query` | `UPDATE`, `INSERT` |
| `export_query` | `INSERT`, `UPDATE` |

The rules, in full:

- **One statement.** A single trailing `;` is fine; a second one is not. `SELECT 1; DROP
  TABLE orders` is rejected with *"must be a single SQL statement (remove the extra
  `;`)"*.
- **Leading keyword, after comments are stripped.** `-- SELECT` followed by a
  `DELETE` does not sneak through.
- **No other statement's keyword, anywhere.** SQL Server runs statements written one
  after another without a `;`, so words that only begin some other statement — `DELETE`,
  `DROP`, `CREATE`, `ALTER`, `TRUNCATE`, `MERGE`, `EXEC`, `DECLARE`, `WAITFOR`, `USE`,
  `GRANT` and the like — are refused anywhere outside a string, a comment or a quoted
  name. A read field also refuses `INSERT`, `INTO` and any `UPDATE` other than
  `FOR UPDATE`. A column that happens to share one of these names must be quoted:
  `"use"`, `` `use` `` or `[use]`.
- **`WITH` is not a read.** A CTE can lead an `UPDATE` or `DELETE` on MySQL 8 and
  PostgreSQL, so common table expressions are rejected in the read fields even when the
  CTE is innocent. Use a subquery or a view instead.
- **Only syntax every database reads the same way.** Where MySQL, PostgreSQL, SQL Server
  and SQLite disagree, the query is refused rather than read one way. So these are not
  allowed: MySQL's executable comments and optimizer hints (`/*! … */`, `/*+ … */`), `#`
  comments, `--` with no space after it, a comment nested inside a comment, PostgreSQL
  dollar quotes (`$$ … $$`), a backslash inside a quoted string, and a quote inside a
  `[bracketed]` or `` `backticked` `` name. Write comments as `-- ` or `/* … */`.

A violation on save is a form validation error. A violation at execution time — a query
saved before a rule tightened, say — aborts the run with the same message, recorded as a
configuration failure.

This is a guard on statement *type*. It is not a substitute for
[database privileges](#database-privileges): a `SELECT` against a table the account can
read is allowed by the guard, whatever that table holds, and a `SELECT` can still call a
function that has side effects. The account's grants are the real limit.

### `max_affected_rows`

**Max Affected Rows Per Write**, default `1`. It applies to `mark_exported_query` and
`export_query` — not to the read queries.

Each write runs inside a transaction. If it affects more rows than the cap, the
transaction is **rolled back** and the operation fails permanently:

```
Query affected 4182 rows, exceeding the configured limit of 1 — rolled back.
```

These are per-record operations, so 1 is correct. A write affecting many rows means a
`WHERE` that does not actually narrow to one — the usual causes being a predicate on a
column that is not unique (a customer or batch reference rather than the order key), or a
statement that uses `:shipment_reference` only in its `SET` clause while the `WHERE`
matches a whole status:

```sql
-- Both trip the cap. Neither is obviously wrong on sight.
UPDATE orders SET wms_exported_at = NOW() WHERE cust_ref = :shipment_reference
UPDATE orders SET last_ref = :shipment_reference WHERE status = 'R'
```

The cap is what turns that from "the ERP's entire order table is now marked shipped" into
one failed export. Check the affected-row count in the audit log after the first live
run: a write that is quietly hitting two rows every time is the thing this catches
before the schema ever holds enough rows to matter.

Raise it only for a schema that legitimately holds several rows per shipment, and only to
the number that schema actually implies.

### Previewing

**Preview Queries**, at the foot of the Database Query section, runs the read queries
against the configured connection and shows the first five rows twice: as raw source
columns, and as the internal fields your mapping resolves them to. A mapping that is
quietly dropping a column shows up here rather than mid-import. The items and status
queries are run for the first previewed shipment; the status query's second view is the
columns the status check reads, so a missing alias shows up as an empty one.

It never writes. The mark-exported and export queries are *prepared and discarded* — a
syntax and parameter check only. Read queries are bounded by consuming five rows rather
than by rewriting your SQL, and a ten-second statement timeout is applied where the
driver supports one.

A failing items or status query is reported against its own label instead of aborting,
so a broken one still lets you see the shipment rows.

---

## Field mapping

`field_mapping` translates the column names your query returns into PolyBag's internal
field names. It is applied by
[`FieldMapper`](../../app/Services/ShipmentImport/FieldMapper.php): for each
`external => internal` pair, if the row has a key named `external`, copy its value to
`internal`, [trimmed unless it is an ID](#shipment_items_query). No type coercion, no
fallbacks, no case-insensitivity.
A column the mapping does not name is dropped.

### Defaults

These are the defaults in
[`DataSourceFactory::databaseConfigFor()`](../../app/Services/ShipmentImport/DataSourceFactory.php).
The left column is what your query must name the column — with `AS` aliases, usually.

**Shipments** (`field_mapping.shipment`)

| Source column | Internal field | |
| --- | --- | --- |
| `id` | `shipment_reference` | **required** |
| `address1` | `address1` | **required** |
| `city` | `city` | **required** |
| `first_name` | `first_name` | |
| `last_name` | `last_name` | |
| `company` | `company` | |
| `address2` | `address2` | |
| `state` | `state_or_province` | warns if missing where the country needs one |
| `zip` | `postal_code` | warns if missing or malformed for US |
| `country` | `country` | defaults to `US` |
| `phone` | `phone` | normalized to E.164; warns if unparseable |
| `email` | `email` | dropped with a warning if invalid |
| `value` | `value` | rejects the row if non-numeric or negative |
| `shipping_method` | `shipping_method_id` | a *reference*, resolved — see below |
| `channel` | `channel_id` | a *reference*, resolved — see below |
| `duties_terms` | `duties_terms` | `ddp` or `ddu`, any case; `dap` is read as `ddu`, since Incoterms 2010 replaced DDU with DAP. Overrides the client's duties policy for this order |
| `seller_tax_regime` | `seller_tax_regime` | `ioss`, `uk_vat`, `voec` or `arn`, any case. Given with `seller_tax_number` or not at all |
| `seller_tax_number` | `seller_tax_number` | checked against the regime: IOSS `IM` + 10 digits, UK VAT `GB` + 9 or 12 digits, VOEC 7 digits, ARN 12 digits. Spaces removed. Replaces the client's registration for that regime |
| `recipient_tax_id_type` | `recipient_tax_id_type` | `cpf`, `cnpj`, `pccc`, `vat` or `other`, any case. Given with `recipient_tax_id` or not at all |
| `recipient_tax_id` | `recipient_tax_id` | checked against the type: CPF and CNPJ check digits (punctuation removed; alphanumeric CNPJs accepted), PCCC `P` + 12 digits; a VAT or other ID up to 50 characters. Purged with the address by PII retention |
| `export_itn` | `export_itn` | the AESDirect ITN, `X` + 14 digits |

A malformed `duties_terms` or seller registration (a value that names no term or regime,
a number that fails its format, or one of the pair without the other) rejects the row;
the import log names the field and the reason against the row's shipment reference. A
malformed recipient tax ID or ITN does not: the order imports without it, and a warning
on the Shipment says which field was dropped and why, without repeating the value. The
label check stops the label until someone fixes it.

What a NULL means depends on whether the query returns the column at all:

| The query | Duties terms, seller registration, recipient tax ID | `export_itn` |
| --- | --- | --- |
| does not select the column | a re-import keeps the stored value | keeps |
| selects it, and it is NULL or blank | a re-import **clears** the stored value | keeps — a manager records the ITN after filing |
| selects it with a value | a re-import replaces the stored value | replaces |

So an ERP that withdraws DDP, or a registration that no longer applies, stops being
declared on the next import. A column you do not want PolyBag to manage is one to leave
out of the query, not to return as NULL.

**Items** (`field_mapping.shipment_item`)

| Source column | Internal field | |
| --- | --- | --- |
| `source_item_id` | `source_item_id` | A stable key, different for every line of an order and compared exactly. Needed when an order can list one SKU on two lines; without it, such an order is refused. |
| `sku` | `sku` | required in practice — no SKU, no product, row left out |
| `name` | `name` | falls back to the SKU when absent |
| `description` | `description` | |
| `barcode` | `barcode` | |
| `quantity` | `quantity` | defaults to 1. A whole number: `1.5` is stored as 2, and the run reports it |
| `weight` | `weight` | written to the Product, not the item |
| `value` | `value` | the **unit** price, not the line total — declared per unit on customs forms, times the quantity |
| `transparency` | `transparency` | Amazon Transparency code |
| `hs_code` | `hs_tariff_number` | written to the Product, like `weight`. Declared on international customs forms. |
| `country_of_origin` | `country_of_origin` | written to the Product. Two-letter ISO code; a product without one is declared as `US`. |
| `mpn` | `manufacturer_part_number` | written to the Product. The manufacturer's part or model number — the EU NS-PID, required with the SKU on every line of a consumer shipment into the EU. Up to 100 characters. |

### Fields with no default mapping

These internal fields are honored if you map a column to them, but nothing maps to them
out of the box:

| Internal field | On | Notes |
| --- | --- | --- |
| `source_record_id` | shipment | The key used for dedupe and bound as `:shipment_reference`, or as `:source_record_id` in the export query. Defaults to `shipment_reference` when not mapped. Map it separately when the ERP's stable internal ID differs from the human-facing order number. Once mapped, it must have a value on every row: a NULL or blank one rejects the row. |
| `phone_extension` | shipment | Otherwise parsed out of `phone` |
| `deliver_by` | shipment | The date the order must arrive by |
| `ordered_at` | shipment | When the customer placed the order. Printed on the pack slip, which otherwise shows the date PolyBag imported the order. A value without a UTC offset is read in the default location's timezone. |
| `ship_by` | shipment | The date the order must leave by. Shown on the Shipments list, which can filter to orders due to ship today or overdue. |
| `currency` | shipment | The ISO 4217 code the order was paid in (`CAD`, `EUR`), any case. The shipment's `value` and every item's `value` are in it. Unmapped, NULL or blank means `USD`; any value that is not three letters rejects the row. PolyBag converts at the ECB reference rate only where a rule is stated in another currency, such as the $2,500 export filing threshold. |
| `metadata` | shipment | JSON-encoded as stored |
| `location_id` | shipment | PolyBag's numeric `Location` ID, not a name or the ERP's warehouse code |
| `gtin` | item | Written to the Product. A UPC, EAN or GTIN-14 — the EU S-PID. Declared only when its check digit is valid; otherwise the `barcode` is used when that is a valid GTIN, and nothing when neither is. |
| `is_media` | item | Written to the Product, like `weight`. Marks it as media, so a Package of only media items can be sold USPS Media Mail. Reads `1`/`0`, `true`/`false`, `t`/`f`, `yes`/`no`, `y`/`n` and `on`/`off`, in any case. A NULL or any other value leaves the flag unchanged, and other values log a warning. Unmapped, an import never clears a flag set by hand. |

### Overriding the mapping

**There is no form field for `field_mapping`.** The whole map is replaced, not merged, by
whatever is in `settings.field_mapping` — so an override must list every field you want,
not just the ones that differ.

The practical approach is therefore to **alias in SQL** rather than override the map:

```sql
SELECT o.order_no AS id, o.ship_addr1 AS address1, ...
```

That keeps the mapping at its defaults, keeps the translation visible next to the query
it belongs to, and is what the [worked example](#a-worked-example) does. Reach for an
override only when you cannot alias — table mode against a table you do not control.

To override, write the setting directly:

```php
$source = App\Models\DataSource::find(3);
$source->settings = array_merge($source->settings, [
    'field_mapping' => [
        'shipment' => ['ORDNO' => 'shipment_reference', 'ADDR1' => 'address1', /* … all of them … */],
        'shipment_item' => ['ITEMNO' => 'sku', 'QTY' => 'quantity'],
    ],
]);
$source->save();
```

Then use **Preview Queries** to confirm the mapped columns are what you expect.

### References that get resolved

`shipping_method_id` and `channel_id` are misleadingly named: after mapping they hold the
*source's* string, not a PolyBag ID. Each is resolved against the client's aliases
(Shipping Method Aliases, Channel Aliases) and nothing else. A reference that happens to
equal a PolyBag ID is not matched to it: your ERP's `1` has nothing to do with the method
PolyBag numbered 1. If your source really does send PolyBag IDs, add an alias for each.

An unresolved reference is not an error. The shipment imports with
`shipping_method_reference` set and `shipping_method_id` null, which is what surfaces it
for mapping. Aliases are client-scoped, so a multi-client source needs the alias on each
client that uses it.

### Multi-client sources

With multi-client mode on, a Data Source normally belongs to one **Client**. A single ERP
database holding several brands can instead route each row to its own client:

1. Set **Client Column** (`client_column`) to the column in each shipment row that names
   the brand.
2. Leave the source's **Client** field alone — it is ignored per row when a client column
   is set.

The column's value is carried alongside the mapped row as `_client_column_value` and
matched to a `Client` **by name, case-insensitively, trimmed**. Not by code, not by ID.

A value matching no client is **not an error**: the row imports against the source's
default client instead. So a brand renamed in PolyBag but not in the ERP silently starts
landing under the wrong client. Keep client names in step with whatever the ERP calls
them, and check the preview's `client_name` column after adding a brand.

**Record IDs must be unique across clients.** A shipment is known by its connection and record
ID, not its client, so two brands that both number an order `1001` cannot share a connection
as they are: both orders are refused. Select an ID that includes the brand, such as
`CONCAT(o.brand_id, '-', o.order_no) AS record_id`, map it to `source_record_id`, and compare
against the same expression in every other query: with `:shipment_reference` in the items,
status and mark-exported queries, and with `:source_record_id` in the export query. There
`:shipment_reference` is the order number, which both brands have.

The column is read from the **raw** row, so it needs no mapping entry — but it does need
to be in the query's `SELECT` list.

---

## Operating it

### Database privileges

Give PolyBag its own account. Read-only for everything the import needs, with write
access narrowed to the specific columns `mark_exported_query` and `export_query` touch —
which is a materially different thing from "an account that can write to the orders
table".

Column-level `UPDATE` grants are the mechanism, and both MySQL and SQL Server support
them. The statements below were run against MySQL 8.4 and SQL Server 2022 for the
[worked example](#a-worked-example) schema, and the denials were confirmed as well as the
grants.

**MySQL / MariaDB**

```sql
CREATE USER 'polybag_import'@'%' IDENTIFIED BY 'a-long-random-password';

-- Read: only the tables the queries actually name.
GRANT SELECT ON erp.orders      TO 'polybag_import'@'%';
GRANT SELECT ON erp.order_lines TO 'polybag_import'@'%';

-- Write: only the columns mark_exported_query sets.
GRANT UPDATE (wms_exported_at) ON erp.orders TO 'polybag_import'@'%';

-- Write: only the columns export_query sets. Omit if export is off.
GRANT UPDATE (tracking_no, carrier_name, service_name, actual_weight, shipped_at)
  ON erp.orders TO 'polybag_import'@'%';
```

Narrow `'%'` to the address PolyBag connects from — the app container's, or `127.0.0.1`
when it arrives through an SSH tunnel.

**SQL Server**

```sql
-- The placeholder below is shaped to satisfy CHECK_POLICY; replace the value,
-- keeping the mix of character classes. See the note under this block.
CREATE LOGIN polybag_import WITH PASSWORD = 'Rep1ace-Me-With-A-Random-Value7', CHECK_POLICY = ON;
GO
USE erp;
GO
CREATE USER polybag_import FOR LOGIN polybag_import;
GO

GRANT SELECT ON OBJECT::dbo.orders      TO polybag_import;
GRANT SELECT ON OBJECT::dbo.order_lines TO polybag_import;

GRANT UPDATE ON OBJECT::dbo.orders (wms_exported_at) TO polybag_import;

GRANT UPDATE ON OBJECT::dbo.orders
      (tracking_no, carrier_name, service_name, actual_weight, shipped_at)
      TO polybag_import;
GO
```

With `CHECK_POLICY = ON` the password must satisfy the server's complexity policy — at
least eight characters from three of {uppercase, lowercase, digits, symbols} — or
`CREATE LOGIN` fails with *"Password validation failed"* and every statement after it
fails too, since the user was never created.

Do **not** add the login to `db_datareader`/`db_datawriter`. `db_datawriter` grants
`INSERT`, `UPDATE` and `DELETE` on every table in the database, which gives away the
entire point of the column-level grants.

What this buys, verified against both servers: a `DELETE` is refused, and an `UPDATE` of
any column outside the granted list is refused *by column name*. `RawSqlGuard` already
blocks a `DELETE` in a query field — but the guard protects against a misconfigured
PolyBag, and the grants protect against a compromised one.

Two more, worth checking on the ERP side:

- The read queries run on a schedule against a production OLTP database. Point them at a
  replica where one exists.
- Grant `SELECT` on tables, not on the whole schema. A query that joins a table nobody
  meant PolyBag to read will then fail loudly instead of working.

### Scheduling

**Import Schedule** (`schedule_interval`) on the Data Source: every 5 / 15 / 30 minutes,
hourly, every 6 hours, or daily. Blank means manual only.

Scheduling is driven by the `scheduler` container running `schedule:work`, which rebuilds
the schedule from the Data Source table once a minute — so a new or re-scheduled source
is picked up within a minute, with no restart. A source is scheduled only when its
`active` flag is on *and* it has an interval. Each scheduled run is queued on the
**`imports`** queue, the same job as **Run Import**, so it runs in the `import-queue`
container. One import of a source runs at a time: a scheduled run that finds another
still running is skipped, and at most one scheduled run of a source waits in the queue.
Connections share that one worker, so their runs take turns.

Pick an interval against how long a run takes, remembering the items query runs once per
shipment imported, and the [status query](#status_query) once per open shipment. Every 5 minutes against a slow ERP over an SSH tunnel is how you end up with
runs perpetually skipped for overlap.

### Running an import manually

- **UI** — **Run Import Now** on the Data Source edit page, or **Run Import** as a row
  action in the Data Sources table. It queues `RunDataSourceImportJob`, which is
  `WithoutOverlapping` per source, and notifies you when it finishes.

  Overlap is **deferred, not discarded**. A second run queued while the first is going is
  released back to the queue and retried 60 seconds later, up to 60 times — so a
  double-click gives you two imports back to back, not one. That is usually harmless,
  because `mark_exported_query` means the second run finds nothing left to read; without
  it, the second run re-imports everything the first just did. Click once.

  The job runs on the **`imports`** queue and connection, which is the `import-queue`
  container's queue — not `default`. If nothing happens when you click Run Import, check
  that worker before anything else.
- **CLI** —

  ```bash
  php artisan shipments:import --source-id=3
  php artisan shipments:import --all            # every active source
  php artisan shipments:import --source-id=3 --validate-only
  php artisan shipments:import --source-id=3 --dry-run
  ```

  In Docker, prefix with
  `docker compose --profile standalone -f docker-compose.yml -f docker-compose.onprem.yml exec app`.

`--validate-only` checks the configuration and opens the connection without reading
anything. It is the fastest way to tell a credential problem from a query problem.

### Re-importing

**Existing Shipments** (`on_existing`) decides what happens when an import sees a
shipment it has already written:

| Option | Behavior |
| --- | --- |
| Update only if source data changed *(default)* | Rewrites only when the row's checksum — shipment fields **and** its items — differs |
| Always update from source | Rewrites every run |
| Skip (keep local changes) | Never rewrites |

Shipped and cancelled shipments are never updated, whichever is set. A shipment a
manager reopened keeps its status, though the rest of the row still updates. And in
every case, a skipped shipment is still passed to `mark_exported_query`.

### Troubleshooting

**Where to look**

| | |
| --- | --- |
| `storage/logs/shipment-import-YYYY-MM-DD.log` | The import log — run stats, per-row errors, connection failures. Daily, 14 days retained. |
| **Admin → Audit Log** | One `Data Source Query Executed` entry per query execution |
| Notifications | Admins are notified when a run completes *with errors*, and when a run stops before finishing: out of memory, over 30 minutes, or tired of waiting behind another run |

The audit entries record the operation, success/failure, a SHA-256 of the query, the
first 300 characters of it, the **names** of the bound parameters, and the affected-row
count for writes. Deliberately never the parameter values or any returned row — those are
customer order data.

**Common failures**

| Symptom | Cause |
| --- | --- |
| *"Cannot connect to import database. Check connection settings."* | Generic by design — the real driver error is in the import log. On SQL Server, suspect TLS before credentials. |
| *"must be a single SELECT statement…"* | `RawSqlGuard`. A `WITH` clause trips this too. |
| *"must be a single SQL statement (remove the extra `;`)"* | Two statements in one field |
| `SQLSTATE[HY093]: Invalid parameter number` | The items, status or mark-exported query names a parameter other than `:shipment_reference` |
| *"Export query names :x, which the export does not supply."* | The export query names a parameter that is not on [its list](#export_query) |
| *"Query affected N rows, exceeding the configured limit…"* | `max_affected_rows`. The `WHERE` is not narrowing to one row — check it keys on the record ID (`:source_record_id` in the export query), not a customer or batch reference, or an order number two clients share. |
| *"The shipments query returned more than 250,000 rows…"* | The query has no filter on order status or date, so it returns the whole order history. Limit it to open orders. |
| Same orders imported every run | `mark_exported_query` is off, failing, or does not set the flag the shipments query filters on |
| Import reports rows but writes no shipments | Rows failing validation. Check the log for *"Validation errors for shipment …"* — usually a missing `address1` or `city` alias. |
| A line disappeared from a shipment | The items query no longer returns it, so [the next change to the order removed it](#shipment_items_query). |
| One order imported as two shipments | Its record ID came back spelled differently: another case, an accent, or added or dropped spaces. Cancel the extra shipment, and select the ID the same way every time. |
| *"Different orders share the record ID…"* | Two clients number their orders alike, or the query's ID is not the order's: in `SELECT o.*, c.*`, the customer's `id` replaces the order's. Name the columns you need, and map `source_record_id` to an ID only one order has. |
| *"Different lines share the source_item_id…"* | The items query returns several different rows for one line, such as kit components or lots. Select an ID for each row. |
| *"More than one line has the SKU … and no line ID"* | The order lists one SKU on two lines and the items query returns no `source_item_id`. Add the line's own ID: `l.id AS source_item_id`. A connection that overrides `field_mapping` must map it there too. |
| *"Shipment … was imported, but its items differ from the source"* | The order is imported, but not whole: a line has no SKU, a quantity is not a whole number, or a SKU has no Product while `SHIPMENT_IMPORT_AUTO_UPDATE_PRODUCTS=false`. The message names the lines. Check the order before it ships. |
| *"… is a floating-point number too long to read exactly"* | The ID column is a `DOUBLE` or `FLOAT`. Select `CAST(id AS DECIMAL(20, 0))`. |
| *"Source record ID is blank"* | `source_record_id` is mapped, but its column is NULL or empty for that order. Fill it in at the source, or map a column that always has a value. The order imports on the next run. |
| *"Source record ID…"* or *"Shipment reference is not valid UTF-8 text"* / *"is longer than 255 characters"* | The column holds a value PolyBag cannot store. Select a binary key as text: `HEX(id)` on MySQL. A PostgreSQL `bytea` ID needs nothing, unless it is over 126 bytes. |
| A name, SKU or other field shows as `\x41636d65` | The column is a PostgreSQL `bytea`. Select it as text: `convert_from(name, 'UTF8')`. |
| *"Error importing shipment …: Malformed UTF-8 characters…"* | A column of that order or one of its lines is not valid UTF-8, often Latin-1 text in an old schema. Convert it in the query, or correct the value at the source. Only that order is refused. |
| *"Error importing shipment …: Data too long for column 'name' in products"*, or *"Incorrect … value"*, *"Out of range value"* or *"Data truncated"* | That order, or one of its lines, has a value PolyBag cannot store. The error names PolyBag's column and table: `shipments` is the order, `shipment_items` its lines, and `products` the Product a line names. Correct it at the source, or convert it in the query: `LEFT(name, 255)`, `REPLACE(qty, ',', '')`. Only that order is refused, and it imports on the next run. |
| Shipments import, items do not | The items query returned no `sku`, or `:shipment_reference` did not match the items table's key |
| Everything lands under the wrong client | `client_column` value matched no `Client` **name**, so rows fell back to the source's default |
| Tracking written to the wrong order, or to none | The export query matches the record ID column with `:shipment_reference`, which is the order number there. Use `:source_record_id`. |
| Tunnel will not open | Host key missing, or its hostname does not match the SSH Host field exactly |

`Preview Queries` answers most of these faster than the log does, because it shows the
raw and mapped columns side by side.

---

## A worked example

A generic order/order-line schema, the shape most mid-market ERPs land somewhere near.
This is the schema the `GRANT` statements above were verified against.

```sql
CREATE TABLE orders (
  order_no        VARCHAR(20) PRIMARY KEY,
  ship_first_name VARCHAR(60),  ship_last_name VARCHAR(60),
  ship_company    VARCHAR(80),
  ship_addr1      VARCHAR(120), ship_addr2     VARCHAR(120),
  ship_city       VARCHAR(60),  ship_state     VARCHAR(40),
  ship_zip        VARCHAR(20),  ship_country   CHAR(2),
  ship_phone      VARCHAR(40),  ship_email     VARCHAR(120),
  order_total     DECIMAL(10,2),
  ship_via        VARCHAR(40),   -- 'GROUND', '2DAY', …
  order_source    VARCHAR(40),   -- 'web', 'edi', …
  brand_name      VARCHAR(80),   -- multi-client installs only
  status_code     CHAR(1),       -- 'R' released, 'H' hold, 'X' cancelled
  wms_exported_at DATETIME NULL, -- written by mark_exported_query
  tracking_no     VARCHAR(40)  NULL,  -- written by export_query
  carrier_name    VARCHAR(40)  NULL,
  service_name    VARCHAR(60)  NULL,
  actual_weight   DECIMAL(8,2) NULL,
  shipped_at      DATETIME     NULL
);

CREATE TABLE order_lines (
  order_no    VARCHAR(20), line_no INT,
  item_code   VARCHAR(40), item_desc VARCHAR(160), upc VARCHAR(20),
  qty_ordered INT, unit_weight DECIMAL(8,3), unit_price DECIMAL(10,2),
  PRIMARY KEY (order_no, line_no)
);
```

### Connection

| Field | Value |
| --- | --- |
| Driver | MySQL / MariaDB |
| Host / Port | `erp-db.internal` / `3306` |
| Database | `erp` |
| Username / Password | `polybag_import` / *(the account created above)* |
| Import Schedule | Every 15 minutes |
| Existing Shipments | Update only if source data changed |

Use **Test Connection** before going further.

### Shipments query

Every column is aliased to the name the default mapping expects, so no `field_mapping`
override is needed. The `WHERE` clause is what makes this incremental.

```sql
SELECT o.order_no        AS id,
       o.ship_first_name AS first_name,
       o.ship_last_name  AS last_name,
       o.ship_company    AS company,
       o.ship_addr1      AS address1,
       o.ship_addr2      AS address2,
       o.ship_city       AS city,
       o.ship_state      AS state,
       o.ship_zip        AS zip,
       o.ship_country    AS country,
       o.ship_phone      AS phone,
       o.ship_email      AS email,
       o.order_total     AS value,
       o.ship_via        AS shipping_method,
       o.order_source    AS channel,
       o.brand_name      AS client_name
  FROM orders o
 WHERE o.status_code = 'R'
   AND o.wms_exported_at IS NULL
```

`client_name` is not in the mapping and is not meant to be — it is there for
**Client Column**, which reads the raw row. Drop it on a single-client install.

### Items query

```sql
SELECT l.item_code   AS sku,
       l.item_desc   AS name,
       l.item_desc   AS description,
       l.upc         AS barcode,
       l.qty_ordered AS quantity,
       l.unit_weight AS weight,
       l.unit_price  AS value
  FROM order_lines l
 WHERE l.order_no = :shipment_reference
 ORDER BY l.line_no
```

`:shipment_reference` receives the `id` column from the row above — `SO-10041` — bound,
not interpolated.

### Status query

```sql
SELECT CASE
         WHEN o.status_code = 'X'      THEN 'cancelled'
         WHEN o.shipped_at IS NOT NULL THEN 'shipped'
         ELSE 'open'                          -- released, or on hold
       END            AS status,
       o.carrier_name AS external_carrier,
       o.tracking_no  AS external_tracking_number
  FROM orders o
 WHERE o.order_no = :shipment_reference
```

An order cancelled in the ERP, or shipped from it, closes its shipment within one import
run. `shipped_at` and `tracking_no` are also what the export below writes, so an order
PolyBag shipped reads as shipped too; the shipment is already closed by then and is not
asked about. If PolyBag's Label is voided, the tracking number left in the row is
recognized as PolyBag's and the shipment stays open. A hold maps to `open`, not
`cancelled`.

### Mark exported

Toggle **Mark Exported After Import** on:

```sql
UPDATE orders
   SET wms_exported_at = NOW()
 WHERE order_no = :shipment_reference
   AND wms_exported_at IS NULL
```

The second predicate is not required, but it makes the statement idempotent and keeps the
affected-row count at 0 or 1 — never tripping `max_affected_rows`, and never overwriting
the timestamp of the first import.

### Export

Toggle **Write Tracking Back to Source Database** on:

```sql
UPDATE orders
   SET tracking_no   = :tracking_number,
       carrier_name  = :carrier,
       service_name  = :service,
       actual_weight = :weight,
       shipped_at    = NOW()
 WHERE order_no = :source_record_id
```

With a column for it, add `postage_cost = :cost` to write what the Label cost — see the
[parameter list](#export_query).

### Settings not on the form

Leave **Max Affected Rows Per Write** at `1`: every write above touches one order row.

### Result

With the seed rows in that schema, the shipments query returns the two released,
un-exported orders and skips the one on hold. `SO-10041` imports with two items;
`SO-10042` with one. Both orders come back with `wms_exported_at` set, so the next
run returns nothing until the ERP releases another order — and shipping `SO-10041` in
PolyBag writes its tracking number, carrier, service and weight back to the `orders` row.
Setting `SO-10042`'s `status_code` to `X` in the ERP cancels its shipment on the next run.

Confirm all of that with **Preview Queries** before turning the schedule on. Then run
`php artisan shipments:import --source-id=N` once by hand and read
`storage/logs/shipment-import-*.log`.

### ERP-specific notes

Appendices for specific products (SAP Business One, Epicor, Sage, Dynamics) are not here,
because writing them accurately needs access to a real instance of each. They will be
added as real deployments happen. The schema above is generic on purpose — the shape
transfers; the table and column names will not.
