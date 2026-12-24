# AU33_RESTORE_LOGS_OF_NOBODY: a log of a user the restore cannot map is stored for nobody.
BEGIN {
    $from = q~            // As their progress: what they wrote, stored for nobody with its files, is beyond any request to erase it.
            return;
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
