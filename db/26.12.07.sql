-- Widen password column to fit bcrypt hashes
ALTER TABLE `user` MODIFY `password` varchar(255) DEFAULT NULL;

UPDATE `config` SET `value` = '26.12.07' WHERE `attribute` = 'version';
