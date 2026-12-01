ALTER TABLE /*_*/import_requests
  CHANGE request_type request_type ENUM('images', 'remote', 'xml') DEFAULT 'xml' NOT NULL;
