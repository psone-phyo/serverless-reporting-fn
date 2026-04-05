import os

import boto3
from botocore.config import Config


def upload_report_to_r2(file_path, file_name):
    bucket = os.getenv("R2_BUCKET")
    endpoint = os.getenv("R2_ENDPOINT")
    access_key = os.getenv("R2_ACCESS_KEY")
    secret_key = os.getenv("R2_SECRET_KEY")
    public_url = os.getenv("R2_PUBLIC_URL")

    if not all([bucket, endpoint, access_key, secret_key, public_url]):
        raise RuntimeError("R2 environment variables are not fully configured.")

    client = boto3.client(
        "s3",
        endpoint_url=endpoint,
        region_name="auto",
        aws_access_key_id=access_key,
        aws_secret_access_key=secret_key,
        config=Config(s3={"addressing_style": "path"}),
    )

    with open(file_path, "rb") as file_handle:
        client.put_object(
            Bucket=bucket,
            Key=file_name,
            Body=file_handle,
            ContentType="text/csv",
        )

    return f"{str(public_url).rstrip('/')}/{bucket}/{file_name}"
