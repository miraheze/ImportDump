CREATE TABLE /*_*/import_remote_map (
  map_source VARCHAR(255) NOT NULL,
  map_target VARCHAR(64) NOT NULL,
  map_type VARCHAR(16) NOT NULL,
  map_remote_id BIGINT UNSIGNED NOT NULL,
  map_local_id BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY(
    map_source, map_target, map_type,
    map_remote_id
  )
);

CREATE INDEX map_local ON /*_*/import_remote_map (
  map_target, map_type, map_local_id
);
