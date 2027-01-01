# PF_DECISION_DROPPED: the disposition is decided and not handed to the sender.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~$forcedownload = $forcedownload || interactivevideo_pluginfile_forcedownload($filearea, $file->get_mimetype());~;
    $to = q~interactivevideo_pluginfile_forcedownload($filearea, $file->get_mimetype());~;
}
s/\Q$from\E/$to/;
