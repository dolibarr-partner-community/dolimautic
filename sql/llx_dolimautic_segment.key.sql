-- Copyright (C) 2026 Open-DSI <info@open-dsi.fr> - GPL v3 or later
ALTER TABLE llx_dolimautic_segment ADD UNIQUE INDEX uk_dolimautic_segment (entity, fk_category, mautic_segment_id);
ALTER TABLE llx_dolimautic_segment ADD INDEX idx_dolimautic_segment_fk_category (fk_category);
