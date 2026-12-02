# K22S_import_can_access: the import source asks can_access_course() again.
BEGIN {
    $from = q~        if (!\mod_interactivevideo\local\coursestaff::enters($sourcecourse)) {~;
    $to = q~        if (!can_access_course($sourcecourse, null, '', true)) {~;
}
s/\Q$from\E/$to/;
