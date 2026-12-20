-- Block .phar/.php8 uploads in the default file blacklist
UPDATE `config` SET `value` = '/\\.(ph(p[0-9]*|ar|ps|t|tml|\\-s)|aspx?|shtml|exe|dll)$/i' WHERE `attribute` = 'security.file_blacklist' AND `value` LIKE '%ph(p([3457s]%';

UPDATE `config` SET `value` = '26.12.20' WHERE `attribute` = 'version';
