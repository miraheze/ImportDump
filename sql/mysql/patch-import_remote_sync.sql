CREATE TABLE /*_*/import_remote_sync (
  sync_source VARCHAR(255) NOT NULL,
  sync_target VARCHAR(64) NOT NULL,
  sync_kind VARCHAR(16) NOT NULL,
  sync_timestamp BINARY(14) NOT NULL,
  PRIMARY KEY(
    sync_source, sync_target, sync_kind
  )
) /*$wgDBTableOptions*/;
