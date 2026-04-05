import os

import pymysql


def create_db_connection():
    host = os.getenv("DB_HOST", "127.0.0.1")
    port = int(os.getenv("DB_PORT", "3306"))
    database = os.getenv("DB_NAME", "")
    user = os.getenv("DB_USER", "")
    password = os.getenv("DB_PASSWORD", "")

    if not database or not user:
        raise RuntimeError("Database environment variables are not configured.")

    return pymysql.connect(
        host=host,
        port=port,
        user=user,
        password=password,
        database=database,
        charset="utf8mb4",
        cursorclass=pymysql.cursors.DictCursor,
        autocommit=True,
    )


def execute_datasets(connection, datasets):
    results = {}

    for name, dataset in datasets.items():
        results[name] = execute_dataset(connection, dataset)

    return results


def execute_dataset(connection, dataset):
    with connection.cursor() as cursor:
        cursor.execute(dataset["sql"], dataset.get("bindings", []))
        return list(cursor.fetchall())

