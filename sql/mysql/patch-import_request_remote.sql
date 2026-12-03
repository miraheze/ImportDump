CREATE TABLE /*_*/import_request_remote (
  request_id BIGINT UNSIGNED NOT NULL,
  remote_api_url VARCHAR(255) NOT NULL,
  remote_site_name VARCHAR(255) NOT NULL,
  remote_license_url VARCHAR(255) DEFAULT '' NOT NULL,
  remote_license_text VARCHAR(255) DEFAULT '' NOT NULL,
  remote_pages INT UNSIGNED NOT NULL,
  remote_revisions BIGINT UNSIGNED NOT NULL,
  remote_files INT UNSIGNED NOT NULL,
  remote_options BLOB NOT NULL,
  remote_rights BLOB DEFAULT NULL,
  PRIMARY KEY(request_id)
) /*$wgDBTableOptions*/;
