# bs19_validation_reads_posted_address: Validate an upload against its posted URL field.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~                    ? \mod_interactivevideo\local\bunnystream::upload_url($bunnyupload)~;
    $to = q~                    ? (string) ($data['videourl'] ?? '')~;
}
s/\Q$from\E/$to/;
