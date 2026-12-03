CREATE TABLE import_request_remote (
  request_id BIGINT NOT NULL,
  remote_api_url VARCHAR(255) NOT NULL,
  remote_site_name VARCHAR(255) NOT NULL,
  remote_license_url VARCHAR(255) DEFAULT '' NOT NULL,
  remote_license_text VARCHAR(255) DEFAULT '' NOT NULL,
  remote_pages INT NOT NULL,
  remote_revisions BIGINT NOT NULL,
  remote_files INT NOT NULL,
  remote_options TEXT NOT NULL,
  remote_rights TEXT DEFAULT NULL,
  PRIMARY KEY(request_id)
);
