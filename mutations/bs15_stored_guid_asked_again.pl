# bs15_stored_guid_asked_again: Ask is_upload_of() for the video the activity already holds, refusing a colleague's save.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        if (self::is_kept($guid, $instanceid)) {
            return null;
        }
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
