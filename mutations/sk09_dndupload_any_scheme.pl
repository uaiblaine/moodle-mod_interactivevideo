# SK09_dndupload_any_scheme: A dropped row keeps an address of any scheme.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        $video->videourl = \\mod_interactivevideo\\local\\external_url::clean($video->videourl ?? '');
~;
    $to = q~        $video->videourl = trim((string) ($video->videourl ?? ''));
~;
}
s/\Q$from\E/$to/;
