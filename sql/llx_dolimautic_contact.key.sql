-- Copyright (C) 2026 Open-DSI <info@open-dsi.fr> - GPL v3 or later
ALTER TABLE llx_dolimautic_contact ADD UNIQUE INDEX uk_dolimautic_contact (entity, fk_socpeople);
ALTER TABLE llx_dolimautic_contact ADD INDEX idx_dolimautic_contact_mautic_id (mautic_id);
ALTER TABLE llx_dolimautic_contact ADD INDEX idx_dolimautic_contact_status (status);
