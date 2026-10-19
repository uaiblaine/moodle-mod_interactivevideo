# XG_any_context: an export is served through another activity.
BEGIN {
    $from = q~if ($file->get_filearea() !== self::FILEAREA || (int) $file->get_contextid() !== (int) $context->id) {~;
    $to = q~if ($file->get_filearea() !== self::FILEAREA) {~;
}
s/\Q$from\E/$to/;
