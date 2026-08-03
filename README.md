<div align="center">

# Serverless SQL-to-CSV Report Engine

**Turn signed JSON requests into downloadable, multi-section CSV reports.**

A configurable PHP serverless function that queries MySQL, streams report rows to CSV, uploads the result to Cloudflare R2, and optionally emails the download link.

![PHP](https://img.shields.io/badge/PHP-8.2-777BB4?logo=php&logoColor=white)
![DigitalOcean Functions](https://img.shields.io/badge/DigitalOcean-Functions-0080FF?logo=digitalocean&logoColor=white)
![MySQL](https://img.shields.io/badge/MySQL-PDO-4479A1?logo=mysql&logoColor=white)
![Cloudflare R2](https://img.shields.io/badge/Cloudflare-R2-F38020?logo=cloudflare&logoColor=white)

</div>

## Why this project?

Reporting requirements change often: a new column, another total, a different grouping, or data from another project. This function keeps those choices in the request payload instead of hard-coding a separate export endpoint for every report.

One authenticated request describes the SQL datasets, output columns, calculations, groupings, totals, and email recipients. The function handles the rest.

## Highlights

- **Config-driven reports** — define datasets and sections with JSON
- **Multi-section CSV files** — combine detailed tables and grouped summaries in one export
- **Memory-conscious processing** — unbuffered PDO reads and streamed CSV writes support large datasets
- **Prepared SQL statements** — pass query values separately through `bindings`
- **Calculated columns** — multiply, add, or subtract fields without changing the query
- **Flexible data extraction** — read nested values from JSON or PHP-serialized database fields
- **Reusable datasets** — use the same query as the source for multiple report sections
- **Multiple projects** — select from allow-listed project-specific database connections
- **Secure invocation** — IP allow-listing, HMAC-SHA256 signatures, and timestamp expiry
- **Cloud delivery** — upload reports to Cloudflare R2 and return a public URL
- **Optional notifications** — send a customizable HTML email through any compatible SMTP provider

## How it works

```mermaid
flowchart LR
    A[Signed JSON request] --> B[IP and HMAC validation]
    B --> C[Payload validation]
    C --> D[(Selected MySQL database)]
    D --> E[Streaming CSV builder]
    E --> F[(Cloudflare R2)]
    F --> G[JSON response with URL]
    F -. optional .-> H[SMTP notification]
```

The function is deployed from `project.yml` as a public DigitalOcean Functions web action. Application-level authorization happens before a database connection is opened.

## Example request

```json
{
  "project": "acme",
  "file_name": "monthly-sales.csv",
  "format": "csv",
  "datasets": {
    "sales": {
      "sql": "SELECT route, reference_no, seat_qty, price FROM bookings WHERE created_at BETWEEN ? AND ?",
      "bindings": ["2026-07-01 00:00:00", "2026-07-31 23:59:59"]
    }
  },
  "sections": [
    {
      "type": "table",
      "title": "Monthly Sales",
      "source": "sales",
      "columns": [
        { "key": "route", "header": "Route" },
        { "key": "reference_no", "header": "Reference" },
        { "key": "seat_qty", "header": "Seats" },
        {
          "header": "Amount",
          "multiply": ["seat_qty", "price"]
        }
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
  ],
  "mail": {
    "to": ["reports@example.com"],
    "subject": "July sales report",
    "body": "<p>Your report is ready: <a href=\"{{url}}\">{{file_name}}</a></p>"
  }
}
```

Successful response:

```json
{
  "success": true,
  "file": "monthly-sales.csv",
  "url": "https://reports.example.com/monthly-sales.csv",
  "dataset_counts": {
    "sales": 2480
  },
  "section_count": 1,
  "format": "csv",
  "mail": {
    "sent": true,
    "recipient_count": 1,
    "recipients": ["reports@example.com"]
  }
}
```

## Report capabilities

### Section types

| Type | Purpose | Key options |
| --- | --- | --- |
| `table` | Writes one CSV row per database row | `title`, `source`, `columns`, `summary_rows` |
| `group_summary` | Groups rows and sums selected columns | `group_by`, `aggregate: "sum"` |

Sections are separated by two blank CSV rows. A dataset can be referenced by more than one section; each section executes its source query independently so rows can be streamed instead of retained in memory.

### Column transformations

Columns support direct field mapping plus:

- `fallback` — use another field when the primary value is empty
- `enum` — map stored values to display labels
- `multiply` — multiply two or more fields
- `add` / `subtract` — calculate a value from related fields
- `extract` — decode JSON or PHP-serialized content and resolve a nested dot path
- `aggregate: "sum"` — accumulate a column inside a `group_summary`

Summary cells support literal labels, `sum`, and `row_count`. See the [package reference](packages/reporting/ps_report_challenge/README.md) for extended payload examples.

## Getting started

### Prerequisites

- PHP 8.2 with PDO MySQL
- Composer
- A MySQL-compatible database
- A Cloudflare R2 bucket with public access or a custom public domain
- DigitalOcean `doctl` configured for Serverless Functions
- An SMTP account only if email delivery is used

### 1. Install dependencies

```bash
cd packages/reporting/ps_report_challenge
composer install --no-dev --optimize-autoloader
cd ../../..
```

### 2. Configure the environment

```bash
cp .env.example .env
```

Fill in `.env` with database, R2, authorization, and optional mail credentials. The file is ignored by Git.

For a single default database, configure the five `DB_*` values. For multiple projects, define the allow-list and one connection string per project:

```dotenv
PROJECTS=acme|northwind
ACME_DB=host=db.example.com;port=3306;database=acme;user=report_reader;password=replace_me
NORTHWIND_DB=host=db2.example.com;port=3306;database=northwind;user=report_reader;password=replace_me
```

Select a connection by adding `"project": "acme"` to the request. If `project` is omitted, the default `DB_*` connection is used.

### 3. Deploy

From the repository root:

```bash
doctl serverless deploy . --remote-build --env .env
```

The deployment manifest provisions `reporting/ps_report_challenge` with the PHP 8.2 runtime, 1 GB of memory, and a 60-second timeout.

## Request authentication

Every request must include:

```text
X-Timestamp: <10-digit Unix timestamp>
X-Signature: <HMAC-SHA256 digest>
```

The server filters the business payload, recursively sorts object keys, JSON-encodes it without escaped slashes or Unicode, and signs:

```text
X-Timestamp + "\n" + canonical JSON payload
```

Use `REPORT_SIGNATURE_SECRET` as the HMAC secret. Requests outside `REPORT_SIGNATURE_TTL_SECONDS` are rejected. `ALLOWED_IPS` accepts `*` or a comma-separated list of caller IPs.

For example, given a request in `request.json`, `jq -cS` produces the same recursively sorted compact JSON expected by the function:

```bash
request_timestamp="$(date +%s)"
request_body="$(jq -cS . request.json)"
signature_secret="replace_with_your_shared_secret"
request_signature="$(printf '%s\n%s' "$request_timestamp" "$request_body" \
  | openssl dgst -sha256 -hmac "$signature_secret" \
  | awk '{print $2}')"

curl --request POST "https://YOUR_FUNCTION_URL" \
  --header "Content-Type: application/json" \
  --header "X-Timestamp: $request_timestamp" \
  --header "X-Signature: $request_signature" \
  --data "$request_body"
```

> [!IMPORTANT]
> Keep `REPORT_SIGNATURE_DEBUG=false` in production. Debug mode may include request and signature details in failed responses.

## Environment variables

| Variable | Required | Description |
| --- | --- | --- |
| `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASSWORD` | When no project is selected | Default MySQL connection |
| `PROJECTS`, `<PROJECT>_DB` | For project selection | Allowed names and their connection strings |
| `R2_BUCKET`, `R2_ENDPOINT` | Yes | R2 bucket and account S3 endpoint |
| `R2_ACCESS_KEY`, `R2_SECRET_KEY` | Yes | R2 API credentials |
| `R2_PUBLIC_URL` | Yes | Public bucket URL or custom domain |
| `ALLOWED_IPS` | Yes | `*` or comma-separated caller IPs |
| `REPORT_SIGNATURE_SECRET` | Yes | Shared HMAC secret |
| `REPORT_SIGNATURE_TTL_SECONDS` | Yes | Maximum accepted clock difference |
| `REPORT_SIGNATURE_DEBUG` | No | Adds signature diagnostics; defaults to `false` |
| `MAIL_HOST`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_FROM_ADDRESS` | With `mail` | SMTP connection and sender identity |
| `MAIL_PORT`, `MAIL_ENCRYPTION`, `MAIL_FROM_NAME` | With `mail` | SMTP options; defaults are supported in code |
| `MAIL_SMTP_DEBUG` | No | Enables verbose SMTP diagnostics |

## Project structure

```text
.
├── project.yml                         # DigitalOcean Functions manifest
├── .env.example                        # Configuration template
└── packages/reporting/ps_report_challenge
    ├── index.php                       # Function entry point
    ├── report.php                      # Request orchestration and responses
    ├── composer.json                   # AWS SDK and PHPMailer dependencies
    └── src
        ├── Authorization.php            # IP and HMAC checks
        ├── Request.php                  # Parsing, canonicalization, validation
        ├── Database.php                 # PDO and project connection selection
        ├── CsvReportBuilder.php         # Streaming reports and transformations
        ├── R2Uploader.php               # S3-compatible R2 upload
        ├── Mailer.php                   # SMTP delivery and templates
        ├── Environment.php              # Required configuration helper
        └── Http.php                     # Web action response formatting
```

## Security notes

- Use a **read-only database account**. Authenticated callers supply SQL, so database permissions are the final boundary around accessible data.
- Use query `bindings` for all dynamic values; never interpolate untrusted input into SQL.
- Rotate HMAC, database, R2, and SMTP credentials regularly.
- Restrict `ALLOWED_IPS` in production and keep the signature expiry window short.
- Serve R2 objects through an appropriately configured public domain. The function returns a public URL, not a presigned URL.

## Current scope

- CSV output only
- MySQL through PDO
- `table` and `group_summary` sections
- Synchronous report generation with a 60-second deployed timeout
- Public R2 URLs; object lifecycle and cleanup are managed outside the function

---

Built as a compact demonstration of secure serverless orchestration, streaming data exports, configurable reporting, and cloud object delivery in plain PHP.
