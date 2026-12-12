# be04_any_video_saved: Store any video of the library, granted or not.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        if (self::is_grantable($guid, $courseid, $userid)) {
            return null;
        }
        return $notallowed;~;
    $to = q~        return null;~;
}
s/\Q$from\E/$to/;
