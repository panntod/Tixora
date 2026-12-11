<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/../api/config/Database.php';
require_once __DIR__.'/../api/helpers/SchemaHelper.php';
try {
    $db=Database::getInstance()->getConnection();SchemaHelper::requireCurrent($db);
    $root=dirname(__DIR__).'/assets/uploads';
    $refs=[];$other=0;
    $q=$db->query("SELECT banner_url AS path FROM events WHERE banner_url IS NOT NULL UNION ALL SELECT foto_profil FROM users WHERE foto_profil IS NOT NULL");
    while(($row=$q->fetch(PDO::FETCH_ASSOC))!==false){
        $v=ltrim(trim((string)$row['path']),'/');
        if(preg_match('#^assets/uploads/([A-Za-z0-9_-]+\.(?:jpg|jpeg|png|webp))$#iD',$v,$m))$refs[$m[1]]=true;
        elseif($v!=='' && !preg_match('/^default-[1-4]$/D',$v))++$other;
    }
    if(!is_dir($root)||!is_readable($root))throw new RuntimeException('Direktori media tidak tersedia.');
    $files=[];$otherFiles=0;
    foreach(new DirectoryIterator($root) as $f){if($f->isDot()||$f->getFilename()==='.htaccess')continue;
        if(!$f->isLink()&&$f->isFile()&&preg_match('/^[A-Za-z0-9_-]+\.(?:jpg|jpeg|png|webp)$/iD',$f->getFilename()))$files[$f->getFilename()]=true;else ++$otherFiles;}
    $out=['referenced'=>count($refs),'raster_files'=>count($files),'missing'=>count(array_diff_key($refs,$files)),'unreferenced_candidates'=>count(array_diff_key($files,$refs)),'other_reference_formats'=> $other,'other_entries'=>$otherFiles];
    echo json_encode($out,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n";
    // Kandidat orphan bukan izin hapus: audit JSON dan backup dapat merujuk ke berkas tersebut.
    exit($out['missing']>0?1:0);
}catch(Throwable $e){fwrite(STDERR,"Audit media gagal: ".get_class($e)."\n");exit(1);}
