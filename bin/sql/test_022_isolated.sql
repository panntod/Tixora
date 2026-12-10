-- KHUSUS database terisolasi. Ubah no menjadi yes setelah memastikan koneksi.
-- Fixture dan perubahan dibatalkan oleh ROLLBACK pada akhir script.
BEGIN;
SET LOCAL search_path=public,pg_catalog;
SET LOCAL tixora.location_test_confirmed='no';
DO $test$
DECLARE own uuid:=gen_random_uuid(); adm uuid:=gen_random_uuid(); ev uuid:=gen_random_uuid(); req uuid:=gen_random_uuid();
BEGIN
    IF current_setting('tixora.location_test_confirmed')<>'yes' THEN RAISE EXCEPTION 'Test ditolak: konfirmasi database terisolasi'; END IF;
    INSERT INTO users(id,nama,email,password,role_id,is_active,status_pengajuan) VALUES
      (own,'Fixture owner',own::text||'@example.invalid','disabled-test-fixture','b0000000-0000-4000-8000-000000000002',TRUE,'DISETUJUI'),
      (adm,'Fixture admin',adm::text||'@example.invalid','disabled-test-fixture','b0000000-0000-4000-8000-000000000001',TRUE,NULL);
    INSERT INTO events(id,owner_id,judul_event,deskripsi,kuota,tanggal_mulai,tanggal_selesai,nama_tempat,kota,status_verifikasi,location)
      VALUES(ev,own,'Fixture lokasi','Uji migration',5,LOCALTIMESTAMP+interval '2 days',LOCALTIMESTAMP+interval '3 days','Awal','Malang','DISETUJUI',ST_SetSRID(ST_MakePoint(112.61,-7.94),4326)::geography);
    IF (SELECT location_revision FROM events WHERE id=ev)<>0 THEN RAISE EXCEPTION 'FAIL revision default'; END IF;
    INSERT INTO event_location_requests(id,event_id,owner_id,base_revision,old_venue,old_city,old_lat,old_lng,new_venue,new_city,new_lat,new_lng,reason)
      VALUES(req,ev,own,0,'Awal','Malang',-7.94,112.61,'Baru','Malang',-7.95,112.62,'Fixture perubahan');
    IF (SELECT nama_tempat FROM events WHERE id=ev)<>'Awal' THEN RAISE EXCEPTION 'FAIL lokasi pending berubah'; END IF;
    BEGIN
      INSERT INTO event_location_requests(event_id,owner_id,base_revision,old_venue,old_city,old_lat,old_lng,new_venue,new_city,new_lat,new_lng,reason)
      VALUES(ev,own,0,'Awal','Malang',-7.94,112.61,'Lain','Malang',-7.96,112.63,'Fixture duplikat');
      RAISE EXCEPTION 'FAIL pengajuan ganda diterima';
    EXCEPTION WHEN unique_violation THEN RAISE NOTICE 'PASS satu pending per acara'; END;
    BEGIN
      UPDATE event_location_requests SET new_venue='Manipulasi' WHERE id=req;
      RAISE EXCEPTION 'FAIL snapshot dapat diubah';
    EXCEPTION WHEN check_violation THEN RAISE NOTICE 'PASS snapshot immutable'; END;
    BEGIN
      UPDATE event_location_requests SET status='DISETUJUI',resolved_by=adm,resolved_at=clock_timestamp() WHERE id=req;
      RAISE EXCEPTION 'FAIL persetujuan tanpa perubahan resmi diterima';
    EXCEPTION WHEN check_violation THEN RAISE NOTICE 'PASS persetujuan tanpa lokasi resmi ditolak'; END;
    UPDATE events SET status_verifikasi='TERBIT' WHERE id=ev;
    IF (SELECT location_revision FROM events WHERE id=ev)<>0 THEN RAISE EXCEPTION 'FAIL publication invalidates compatible request'; END IF;
    UPDATE events SET nama_tempat='Baru',location=ST_SetSRID(ST_MakePoint(112.62,-7.95),4326)::geography WHERE id=ev;
    UPDATE event_location_requests SET status='DISETUJUI',resolved_by=adm,resolved_at=clock_timestamp() WHERE id=req;
    IF NOT EXISTS(SELECT 1 FROM events WHERE id=ev AND location_revision=1 AND status_verifikasi='TERBIT'
      AND ST_SRID(location::geometry)=4326 AND abs(ST_Y(location::geometry)+7.95)<1e-8 AND abs(ST_X(location::geometry)-112.62)<1e-8
      AND ST_DWithin(location,ST_SetSRID(ST_MakePoint(112.62,-7.95),4326)::geography,1)) THEN RAISE EXCEPTION 'FAIL official point/revision'; END IF;
    RAISE NOTICE 'PASS lokasi resmi, SRID, longitude/latitude, radius, lifecycle, revision';
    BEGIN
      UPDATE event_location_requests SET status='DITOLAK',decision_note='Ulang' WHERE id=req;
      RAISE EXCEPTION 'FAIL keputusan ulang diterima';
    EXCEPTION WHEN check_violation THEN RAISE NOTICE 'PASS keputusan terminal'; END;
    BEGIN
      DELETE FROM event_location_requests WHERE id=req;
      RAISE EXCEPTION 'FAIL histori dapat dihapus';
    EXCEPTION WHEN check_violation THEN RAISE NOTICE 'PASS histori dilindungi'; END;
    RAISE NOTICE 'Semua pengujian SQL selesai; fixture akan di-ROLLBACK.';
END $test$;
ROLLBACK;
