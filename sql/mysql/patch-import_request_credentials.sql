CREATE TABLE /*_*/import_request_credentials (
  request_id BIGINT UNSIGNED NOT NULL,
  credential_username VARCHAR(255) NOT NULL,
  credential_secret BLOB NOT NULL,
  credential_timestamp BINARY(14) NOT NULL,
  PRIMARY KEY(request_id)
) /*$wgDBTableOptions*/;
