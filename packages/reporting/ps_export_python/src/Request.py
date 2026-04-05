import json
import os
import re


def parse_report_request(args):
    payload = args.get("body", args.get("request", args))

    if isinstance(payload, str):
        try:
            payload = json.loads(payload)
        except json.JSONDecodeError as exc:
            raise ValueError("Request body must be valid JSON.") from exc

    if not isinstance(payload, dict):
        raise ValueError("Request payload must be an object.")

    return payload


def validate_report_request(request):
    datasets = request.get("datasets")
    if not isinstance(datasets, dict) or not datasets:
        raise ValueError("Request must include at least one dataset.")

    sections = request.get("sections")
    if not isinstance(sections, list) or not sections:
        raise ValueError("Request must include at least one section.")

    report_format = str(request.get("format", "csv")).lower()
    if report_format != "csv":
        raise ValueError("Only csv format is currently supported.")

    for dataset_name, dataset in datasets.items():
        if not isinstance(dataset_name, str) or not dataset_name:
            raise ValueError("Dataset names must be non-empty strings.")

        if not isinstance(dataset, dict):
            raise ValueError(f"Dataset [{dataset_name}] must be an object.")

        sql = dataset.get("sql")
        if not isinstance(sql, str) or not sql.strip():
            raise ValueError(f"Dataset [{dataset_name}] must include a SQL string.")

        bindings = dataset.get("bindings", [])
        if not isinstance(bindings, list):
            raise ValueError(f"Dataset [{dataset_name}] bindings must be an array.")

    for index, section in enumerate(sections):
        if not isinstance(section, dict):
            raise ValueError(f"Section at index {index} must be an object.")

        source = str(section.get("source", ""))
        if not source or source not in datasets:
            raise ValueError(f"Section at index {index} has an unknown source.")

        columns = section.get("columns")
        if not isinstance(columns, list) or not columns:
            raise ValueError(f"Section at index {index} must include columns.")

        section_type = str(section.get("type", "table"))
        if section_type not in {"table", "group_summary"}:
            raise ValueError(f"Section at index {index} has unsupported type [{section_type}].")

        if section_type == "group_summary":
            group_by = section.get("group_by")
            if not isinstance(group_by, str) or not group_by:
                raise ValueError(f"Group summary section at index {index} must include group_by.")


def build_output_file_name(request):
    requested_name = str(request.get("file_name", "report.csv"))
    sanitized = os.path.basename(requested_name)
    sanitized = re.sub(r"[^A-Za-z0-9._-]", "_", sanitized) or "report.csv"

    if not sanitized.lower().endswith(".csv"):
        sanitized += ".csv"

    return sanitized


def build_dataset_counts(datasets):
    return {name: len(rows) for name, rows in datasets.items()}

