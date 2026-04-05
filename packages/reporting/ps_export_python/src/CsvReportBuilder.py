import csv
import json


def build_csv_report(file_path, request, datasets):
    with open(file_path, "w", newline="", encoding="utf-8") as handle:
        writer = csv.writer(handle)
        sections = request["sections"]

        for index, section in enumerate(sections):
            rows = build_section_rows(section, datasets.get(section["source"], []))
            write_section_to_csv(writer, section, rows)

            if index < len(sections) - 1:
                writer.writerow([])
                writer.writerow([])


def build_section_rows(section, dataset_rows):
    section_type = str(section.get("type", "table"))
    if section_type == "group_summary":
        return build_group_summary_rows(section, dataset_rows)
    return list(dataset_rows)


def write_section_to_csv(writer, section, rows):
    title = str(section.get("title", "")).strip()
    if title:
        writer.writerow([title])

    headers = [str(column.get("header", column.get("key", ""))) for column in section["columns"]]
    writer.writerow(headers)

    for row in rows:
        writer.writerow(map_row_to_csv_line(row, section["columns"]))

    total_config = normalize_total_config(section)
    if total_config["enabled"]:
        writer.writerow(build_total_row(rows, section["columns"], total_config))


def map_row_to_csv_line(row, columns):
    return [format_csv_value(row.get(str(column["key"]), "")) for column in columns]


def build_group_summary_rows(section, dataset_rows):
    group_by = str(section["group_by"])
    columns = section["columns"]
    groups = {}

    for row in dataset_rows:
        group_key = str(row.get(group_by, ""))

        if group_key not in groups:
            groups[group_key] = {}
            for column in columns:
                column_key = str(column["key"])
                groups[group_key][column_key] = 0 if is_summed_column(column) else row.get(column_key, "")

        for column in columns:
            column_key = str(column["key"])

            if is_summed_column(column):
                groups[group_key][column_key] += to_numeric(row.get(column_key, 0))
            elif groups[group_key].get(column_key, "") == "" and column_key in row:
                groups[group_key][column_key] = row[column_key]

    return list(groups.values())


def normalize_total_config(section):
    config = section.get("total_row", section.get("totals", {}))

    return {
        "enabled": bool(config.get("enabled", False)),
        "label": str(config.get("label", "Total")),
        "label_column_index": int(config.get("label_column_index", 0)),
    }


def build_total_row(rows, columns, total_config):
    line = [""] * len(columns)
    label_index = max(0, min(len(columns) - 1, total_config["label_column_index"])) if columns else 0

    if columns:
        line[label_index] = total_config["label"]

    for index, column in enumerate(columns):
        if not is_summed_column(column):
            continue

        column_key = str(column["key"])
        total = sum(to_numeric(row.get(column_key, 0)) for row in rows)
        line[index] = normalize_numeric_output(total)

    return line


def is_summed_column(column):
    return column.get("total") == "sum"


def to_numeric(value):
    if isinstance(value, (int, float)):
        return float(value)

    if isinstance(value, str):
        normalized = value.replace(",", "").replace(" ", "")
        try:
            return float(normalized)
        except ValueError:
            return 0.0

    return 0.0


def normalize_numeric_output(value):
    if float(value).is_integer():
        return str(int(value))
    return f"{value:.2f}"


def format_csv_value(value):
    if isinstance(value, bool):
        return "true" if value else "false"

    if value is None or isinstance(value, (int, float, str)):
        return value

    return json.dumps(value, ensure_ascii=False, separators=(",", ":"))

