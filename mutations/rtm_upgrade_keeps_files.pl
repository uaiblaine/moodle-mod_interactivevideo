# RTM_upgrade_keeps_files: the upgrade leaves the stored exports.
BEGIN {
    $from = q~$fs->delete_area_files((int) $contextid, 'mod_interactivevideo', 'reportexport');~;
    $to = q~~;
}
s/\Q$from\E/$to/;
