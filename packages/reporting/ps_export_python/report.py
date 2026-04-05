import os
import tempfile

from src.Http import web_response
from src.Request import (
    build_dataset_counts,
    build_output_file_name,
    parse_report_request,
    validate_report_request,
)
from src.Database import create_db_connection, execute_datasets
from src.CsvReportBuilder import build_csv_report
from src.R2Uploader import upload_report_to_r2


def main(args=None):
    args = args or {}
    file_path = None
    connection = None

    try:
        request = parse_report_request(args)
        validate_report_request(request)

        connection = create_db_connection()
        datasets = execute_datasets(connection, request["datasets"])

        file_name = build_output_file_name(request)
        fd, file_path = tempfile.mkstemp(prefix="sql_csv_", suffix=f"_{file_name}", dir="/tmp")
        os.close(fd)

        build_csv_report(file_path, request, datasets)
        url = upload_report_to_r2(file_path, file_name)

        return web_response(
            200,
            {
                "success": True,
                "file": file_name,
                "url": url,
                "dataset_counts": build_dataset_counts(datasets),
                "section_count": len(request["sections"]),
                "format": request["format"],
            },
        )
    except Exception as exc:
        return web_response(
            500,
            {
                "success": False,
                "error": str(exc),
            },
        )
    finally:
        if connection is not None:
            connection.close()

        if file_path and os.path.exists(file_path):
            os.unlink(file_path)

