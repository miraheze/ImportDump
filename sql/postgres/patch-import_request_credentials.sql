CREATE TABLE import_request_credentials (
  request_id BIGINT NOT NULL,
  credential_username VARCHAR(255) NOT NULL,
  credential_secret TEXT NOT NULL,
  credential_timestamp TIMESTAMPTZ NOT NULL,
  PRIMARY KEY(request_id)
);
