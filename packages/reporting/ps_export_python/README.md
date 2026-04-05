# SQL CSV Export Python Function

This package is the Python version of `reporting/sql_csv_export`.

It keeps the same folder split and the same request contract, but implements the serverless function in Python.

## Files

- `index.py`
- `report.py`
- `src/Http.py`
- `src/Request.py`
- `src/Database.py`
- `src/CsvReportBuilder.py`
- `src/R2Uploader.py`
- `requirements.txt`

## What It Does

- Accepts the `onesql_different_style.json` request shape
- Executes named SQL datasets with bindings
- Reuses one dataset across many sections
- Builds a CSV file with multiple sections
- Supports `table` and `group_summary`
- Adds totals for columns marked with `"total": "sum"`
- Uploads the CSV file to Cloudflare R2
- Returns the uploaded file URL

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

## Environment Variables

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

## Notes

- Only `csv` format is supported right now.
- This function is synchronous. If you want immediate return without waiting, the next step should be a job-based async design.
