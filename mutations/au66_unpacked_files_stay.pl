# AU66_UNPACKED_FILES_STAY: the unpacked files are left behind.
BEGIN {
    $from = q~$fs->delete_area_files($usercontextid, 'user', 'draft', $unpackedid);~;
    $to = q~~;
}
s/\Q$from\E/$to/;
