# PB_context_erasure_keeps_exports: erasing the activity keeps its exports.
BEGIN {
    $from = q~        get_file_storage()->delete_area_files($context->id, 'mod_interactivevideo', report_export::FILEAREA);
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
