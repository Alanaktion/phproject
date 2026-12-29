<?php

namespace Helper;

/**
 * Shared parts of the cron scripts that turn mail into issues and comments
 */
class MailGateway
{
    /**
     * Pass each message number to a callback, skipping messages that fail
     *
     * @param \IMAP\Connection $inbox
     */
    public static function process($inbox, array $messages, \Log $log, callable $callback): void
    {
        // The framework ends the script on a warning, which would block all later messages
        set_error_handler(function (int $level, string $text, string $file, int $line): bool {
            if ($level & error_reporting()) {
                throw new \ErrorException($text, 0, $level, $file, $line);
            }

            return true;
        });

        try {
            foreach ($messages as $number) {
                try {
                    // Mark as read first, so a message that fails is not tried again on every run
                    imap_setflag_full($inbox, (string) $number, "\\Seen");
                    $callback($number);
                } catch (\Throwable $e) {
                    $log->write(sprintf("Skipped message %s: %s [%s:%s]", $number, $e->getMessage(), $e->getFile(), $e->getLine()));

                    // Stop if the database is gone, to leave the other messages for the next run
                    \Base::instance()->get("db.instance")->exec("SELECT 1");
                }
            }
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Get the headers of a message, with defaults for those that can be missing
     *
     * @param \IMAP\Connection $inbox
     */
    public static function header($inbox, int $number): object
    {
        $header = imap_headerinfo($inbox, $number);
        if (!$header) {
            throw new \RuntimeException("Unable to read the message headers.");
        }

        $header->subject ??= "";
        foreach (["to", "cc"] as $field) {
            // Group names like "undisclosed-recipients:;" have no host
            $header->$field = array_values(array_filter(
                $header->$field ?? [],
                fn(object $address): bool => isset($address->mailbox, $address->host)
            ));
        }

        return $header;
    }
}
