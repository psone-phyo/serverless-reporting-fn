# PS Report Challenge PHP Function

This serverless PHP function accepts a JSON request in the `onesql_different_style.json` style, executes SQL datasets, generates a multi-section CSV report, uploads the file to Cloudflare R2, and returns the file URL.

## What It Can Do

- Accept request payload from `body`, `request`, or direct action arguments
- Execute multiple named SQL datasets with prepared statement bindings
- Reuse one dataset across many report sections
- Generate CSV output with titles and spacing between sections
- Support `table` and `group_summary` sections
- Add custom summary rows
- Extract values from fields stored as JSON or PHP serialized data
- Protect requests with IP whitelist and HMAC signature verification
- Upload the generated CSV to R2
- Optionally email the public report URL through SMTP, including Brevo SMTP

## Current Limitations

- Only `format: "csv"` is supported
- Only `table` and `group_summary` section types are supported
- String concat columns are not supported
- Database connection uses MySQL through PDO
- AWS SDK must be installed with Composer for R2 upload to work
- This function is synchronous

## Required Environment Variables

- `PROJECTS` and one uppercase `<PROJECT>_DB` variable per allowed project, or
  the default `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, and `DB_PASSWORD`
- `R2_BUCKET`
- `R2_ENDPOINT`
- `R2_ACCESS_KEY`
- `R2_SECRET_KEY`
- `R2_PUBLIC_URL`
- `ALLOWED_IPS`
- `REPORT_SIGNATURE_SECRET`
- `REPORT_SIGNATURE_TTL_SECONDS`
- `REPORT_SIGNATURE_DEBUG` (optional; defaults to `false`)

The following are required only when a request includes a `mail` block:

- `MAIL_HOST`
- `MAIL_PORT`
- `MAIL_USERNAME`
- `MAIL_PASSWORD`
- `MAIL_ENCRYPTION`
- `MAIL_FROM_ADDRESS`
- `MAIL_FROM_NAME`
- `MAIL_SMTP_DEBUG`

Copy the root `.env.example` to `.env`, replace every placeholder, and keep
`.env` out of Git. For multiple databases, use:

```text
PROJECTS=abc|another_project
ABC_DB=host=db.example.com;port=3306;database=abc_reporting;user=report_reader;password=replace_me
ANOTHER_PROJECT_DB=host=db2.example.com;port=3306;database=another_reporting;user=report_reader;password=replace_me
```

`|` separates names in `PROJECTS`. A database string uses semicolons between
named fields. Passwords may contain `=`, but must not contain `;` in this format.
Select the connection in the request with `"project": "abc"`. If `project` is
omitted, the five default `DB_*` variables are used.

Deploy the runtime variables from the project root with:

```bash
doctl serverless deploy . --remote-build --env .env
```

`R2_ENDPOINT` is the account S3 endpoint and must not include the bucket name.
`R2_PUBLIC_URL` is the bucket's R2.dev URL or custom public domain; generated
file names are appended directly to it.

## Request Shape

```json
{
  "file_name": "daily-seat-sale.csv",
  "format": "csv",
  "datasets": {
    "bookings": {
      "sql": "select route, ref_no, adult, amount, ticketing_user_group, department, name from bookings where created_at between ? and ?",
      "bindings": ["2026-04-01 00:00:00", "2026-04-30 23:59:59"]
    }
  },
  "sections": [
    {
      "type": "table",
      "title": "Daily Seat Sale",
      "source": "bookings",
      "columns": [
        { "key": "route", "header": "Route" },
        { "key": "ref_no", "header": "Ref No" },
        { "key": "adult", "header": "Seat Qty" },
        { "key": "amount", "header": "Amount" }
      ],
      "summary_rows": [
        {
          "cells": {
            "1": "Total",
            "2": { "type": "sum", "column_index": 2 },
            "3": { "type": "sum", "column_index": 3 }
          }
        }
      ]
    }
  ]
}
```

Optional mail block:

```json
{
  "mail": {
    "to": ["team@example.com", "owner@example.com"],
    "subject": "Customer Balance Report",
    "body": "The latest customer balance report is ready."
  }
}
```

Extract column example:

```json
{
  "type": "table",
  "title": "Vehicle Report",
  "source": "bookings",
  "columns": [
    {
      "header": "Vehicle Plate",
      "extract": {
        "source_field": "informations",
        "format": "auto",
        "path_by_field": {
          "field": "payment_method",
          "map": {
            "offline_sale": "Bus Number Plate",
            "account": "Vehicle Plate"
          }
        },
        "default": "-"
      }
    }
  ]
}
```

Extract column with a fixed path:

```json
{
  "type": "table",
  "title": "Booking Report",
  "source": "bookings",
  "columns": [
    {
      "header": "Transaction Ref",
      "extract": {
        "source_field": "transaction",
        "format": "json",
        "path": "booking.TransactionReferenceNumber",
        "default": "-"
      }
    }
  ]
}
```

The `extract` feature:

- reads from `source_field`
- supports `format` values `json`, `serialized`, or `auto`
- resolves the extraction path from `path` directly, or from `path_by_field.map`
- returns `default` if the value cannot be resolved

Summary row example:

```json
{
  "type": "table",
  "title": "Customer Table",
  "source": "customers",
  "columns": [
    { "key": "name", "header": "Name" },
    { "key": "mobile", "header": "Phone" },
    { "key": "balance_amount", "header": "Balance" },
    { "key": "used_amount", "header": "Used Amount" },
    { "key": "balance_amount", "header": "Net Total", "subtract": ["used_amount"] }
  ],
  "summary_rows": [
    {
      "cells": {
        "0": "Summary",
        "2": { "type": "sum", "column_index": 2 },
        "3": { "type": "sum", "column_index": 3 },
        "4": { "type": "sum", "column_index": 4 }
      }
    }
  ]
}
```

For `group_summary` sections, use `aggregate: "sum"` on columns that should accumulate within each group.

## Authorization

### IP Whitelist

- `ALLOWED_IPS=*` allows all IPs
- `ALLOWED_IPS=1.2.3.4,5.6.7.8` only allows those IPs

### Signature Headers

- `X-Timestamp`
- `X-Signature`

`X-Timestamp` must be a Unix timestamp:

```text
1775398028
```

The signature payload is:

```text
X-Timestamp + "\n" + raw request body
```

The digest is:

```php
hash_hmac('sha256', $payloadToSign, $secret)
```

## File Structure

- `index.php`
- `report.php`
- `src/Http.php`
- `src/Authorization.php`
- `src/Request.php`
- `src/Database.php`
- `src/CsvReportBuilder.php`
- `src/R2Uploader.php`
- `src/Mailer.php`

## Mail Notes

This package now sends email using SMTP credentials. Brevo SMTP works with settings like:

```text
MAIL_HOST=smtp-relay.brevo.com
MAIL_PORT=587
MAIL_USERNAME=your-brevo-smtp-username
MAIL_PASSWORD=your-brevo-smtp-password
MAIL_ENCRYPTION=tls
MAIL_FROM_ADDRESS=your-sender@example.com
MAIL_FROM_NAME=Report Service
```

`MAIL_SMTP_DEBUG=true` can be used temporarily for SMTP troubleshooting.
