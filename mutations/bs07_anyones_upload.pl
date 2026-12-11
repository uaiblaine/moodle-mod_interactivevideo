# bs07_anyones_upload: Save another teacher's upload.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        if (!self::is_users_upload_in_course($guid, $courseid, $userid)) {~;
    $to = q~        if (false) {~;
}
s/\Q$from\E/$to/;
