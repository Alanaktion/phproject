-- SQLite does not enforce column lengths, so bcrypt hashes already fit
UPDATE `config` SET `value` = '26.12.07' WHERE `attribute` = 'version';
