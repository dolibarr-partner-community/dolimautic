-- Copyright (C) 2026 Open-DSI <info@open-dsi.fr> - GPL v3 or later
CREATE TABLE llx_dolimautic_segment
(
	rowid               integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	entity              integer DEFAULT 1 NOT NULL,
	fk_category         integer NOT NULL,
	mautic_segment_id   integer NOT NULL,
	mautic_segment_name varchar(255),
	status              smallint DEFAULT 1 NOT NULL,
	date_creation       datetime NOT NULL,
	fk_user_creat       integer NOT NULL,
	tms                 timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=innodb;
