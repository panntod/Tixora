-- Preserve the PIC display name when a committee contact is deleted.
-- The committee FK remains ON DELETE SET NULL; the snapshot retains historical context.
ALTER TABLE rundowns ADD COLUMN IF NOT EXISTS pic_nama_snapshot VARCHAR(255);

UPDATE rundowns r
SET pic_nama_snapshot = c.nama_panitia
FROM committees c
WHERE r.committee_id = c.id
  AND r.pic_nama_snapshot IS NULL;
