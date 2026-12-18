<?php
declare(strict_types=1);
function envv(string $k,string $d=''):string{return $_ENV[$k]??getenv($k)?:$d;}
$pdo=new PDO('mysql:host='.envv('DB_HOST','localhost').';dbname='.envv('DB_NAME').';charset=utf8mb4',envv('DB_USER'),envv('DB_PASS'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
function esc(?string $v):string{return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');}
function tenant_from_host(PDO $pdo):?array{$host=strtolower(explode(':',$_SERVER['HTTP_HOST']??'')[0]);$parts=explode('.',$host);$slug=$parts[0]??'';if($slug===''||in_array($slug,['www','hpf'],true))return null;$q=$pdo->prepare("SELECT * FROM tenants WHERE slug=? AND status<>'SUSPENDED'");$q->execute([$slug]);return $q->fetch()?:null;}

function ensure_content_schema(PDO $pdo):void{
 $pdo->exec("CREATE TABLE IF NOT EXISTS tenant_content(tenant_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,hero_kicker VARCHAR(120) NULL,hero_title VARCHAR(190) NULL,hero_text TEXT NULL,about_title VARCHAR(190) NULL,about_text TEXT NULL,contact_title VARCHAR(190) NULL,updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
 $pdo->exec("CREATE TABLE IF NOT EXISTS tenant_news(id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,tenant_id BIGINT UNSIGNED NOT NULL,title VARCHAR(220) NOT NULL,summary TEXT NULL,body LONGTEXT NULL,image_url VARCHAR(500) NULL,published_at DATETIME NULL,created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,INDEX(tenant_id),INDEX(published_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
 $pdo->exec("CREATE TABLE IF NOT EXISTS tenant_sponsors(id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,tenant_id BIGINT UNSIGNED NOT NULL,name VARCHAR(190) NOT NULL,logo_url VARCHAR(500) NULL,website_url VARCHAR(500) NULL,sort_order INT NOT NULL DEFAULT 0,INDEX(tenant_id),INDEX(sort_order)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}
ensure_content_schema($pdo);

/* R20.22.0 News permalinks */
try { $pdo->exec("ALTER TABLE tenant_news ADD COLUMN slug VARCHAR(240) NULL AFTER tenant_id"); } catch (Throwable $e) {}
try { $pdo->exec("CREATE UNIQUE INDEX tenant_news_slug_idx ON tenant_news(tenant_id,slug)"); } catch (Throwable $e) {}

try { $pdo->exec("ALTER TABLE tenant_content ADD COLUMN hero_image_url VARCHAR(500) NULL AFTER hero_text"); } catch (Throwable $e) {}

try { $pdo->exec("ALTER TABLE tenant_sports ADD COLUMN image_url VARCHAR(500) NULL AFTER sport_name"); } catch (Throwable $e) {}
