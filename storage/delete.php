<?php
declare(strict_types=1);
require_once __DIR__.'/../includes/auth.php';
wajib_login();
require_once __DIR__.'/../includes/csrf.php';
require_once __DIR__.'/../config/google_drive_lib.php';
if($_SERVER['REQUEST_METHOD']!=='POST'){http_response_code(405);exit('Method tidak diizinkan');}
cloudguru_csrf_require_valid();
try{
 $uid=gdrive_user_id();if($uid<1)throw new RuntimeException('Akun tidak terbaca. Login ulang.');
 $id=trim((string)($_POST['id']??''));if($id===''||!preg_match('/^[A-Za-z0-9_-]+$/',$id))throw new RuntimeException('ID file tidak valid.');
 if(!gdrive_file_belongs_to_user($uid,$id))throw new RuntimeException('File tidak ditemukan atau bukan milik akun Anda.');
 gdrive_api($uid,'DELETE','https://www.googleapis.com/drive/v3/files/'.rawurlencode($id).'?supportsAllDrives=true');
 $folder=(string)($_POST['folder']??'root_folder_id');$allowed=gdrive_allowed_folder_keys();if(!in_array($folder,$allowed,true))$folder='root_folder_id';
 $sub=trim((string)($_POST['sub']??''));
 $redir='/storage/index.php?folder='.rawurlencode($folder).($sub!==''&&preg_match('/^[A-Za-z0-9_-]+$/',$sub)?'&sub='.rawurlencode($sub):'').'&deleted=1';
 header('Location: '.$redir,true,303);exit;
}catch(Throwable $e){error_log('Cloud Guru Drive delete: '.$e->getMessage());http_response_code(400);echo 'Hapus file gagal: '.htmlspecialchars($e->getMessage(),ENT_QUOTES,'UTF-8').' <a href="/storage/index.php">Kembali</a>';}
