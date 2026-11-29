-- Copyright (C) 2026 Open-DSI <info@open-dsi.fr> - GPL v3 or later
CREATE TABLE llx_dolimautic_contact
(
	rowid         integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	entity        integer DEFAULT 1 NOT NULL,
	fk_socpeople  integer NOT NULL,
	mautic_id     integer,
	email         varchar(255),
	hash          varchar(64),
	segments_sent text,
	status        smallint DEFAULT 0 NOT NULL,
	error_msg     text,
	date_sync     datetime,
	tms           timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=innodb;
