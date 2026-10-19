# XM_retry_keeps_old_file: a retried task fails on the file its last attempt left.
BEGIN {
    $from = q~        get_file_storage()->delete_area_files($this->context->id, 'mod_interactivevideo', self::FILEAREA, $itemid);
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
