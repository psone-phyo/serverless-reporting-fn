# PS Report Challenge PHP Function

This serverless PHP function accepts a JSON request in the `onesql_different_style.json` style, executes SQL datasets, generates a multi-section CSV report, uploads the file to Cloudflare R2, and returns the file URL.

## What It Can Do

- Accept request payload from `body`, `request`, or direct action arguments
- Execute multiple named SQL datasets with prepared statement bindings
- Reuse one dataset across many report sections
- Generate CSV output with titles and spacing between sections
- Support `table` and `group_summary` sections
- Add total rows for columns marked with `"total": "sum"`
- Protect requests with IP whitelist and HMAC signature verification
- Upload the generated CSV to R2

## Current Limitations

- Only `format: "csv"` is supported
- Only `table` and `group_summary` section types are supported
- Database connection uses MySQL through PDO
- AWS SDK must be installed with Composer for R2 upload to work
- This function is synchronous

## Required Environment Variables

- `DB_HOST`
- `DB_PORT`
- `DB_NAME`
- `DB_USER`
- `DB_PASSWORD`
- `R2_BUCKET`
- `R2_ENDPOINT`
- `R2_ACCESS_KEY`
- `R2_SECRET_KEY`
- `R2_PUBLIC_URL`
- `ALLOWED_IPS`
- `REPORT_SIGNATURE_SECRET`
- `REPORT_SIGNATURE_TTL_SECONDS`
- `REPORT_SIGNATURE_TIMEZONE`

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
        { "key": "adult", "header": "Seat Qty", "total": "sum" },
        { "key": "amount", "header": "Amount", "total": "sum" }
      ],
      "total_row": {
        "enabled": true,
        "label": "Total",
        "label_column_index": 1
      }
    }
  ]
}
```

## Authorization

### IP Whitelist

- `ALLOWED_IPS=*` allows all IPs
- `ALLOWED_IPS=1.2.3.4,5.6.7.8` only allows those IPs

### Signature Headers

- `X-Timestamp`
- `X-Signature`

`X-Timestamp` must use Myanmar time in this format:

```text
YYYY-MM-DD HH:MM:SS
```

The signature payload is:

```text
X-Timestamp + "\n" + raw request body
```

The digest is:

```php
hash_hmac('sha256', $payloadToSign, $secret)
```

The server reads timezone from `REPORT_SIGNATURE_TIMEZONE` and defaults to `Asia/Yangon`.

## File Structure

- `index.php`
- `report.php`
- `src/Http.php`
- `src/Authorization.php`
- `src/Request.php`
- `src/Database.php`
- `src/CsvReportBuilder.php`
- `src/R2Uploader.php`
