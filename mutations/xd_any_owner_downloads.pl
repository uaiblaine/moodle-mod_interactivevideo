# XD_any_owner_downloads: any viewreport holder downloads another teacher's export.
BEGIN {
    $from = q~if ((int) $file->get_userid() !== (int) $USER->id) {~;
    $to = q~if (false) {~;
}
s/\Q$from\E/$to/;
