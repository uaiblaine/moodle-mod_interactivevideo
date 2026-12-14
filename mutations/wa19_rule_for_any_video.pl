BEGIN {
    $from = q~                && \mod_interactivevideo\local\bunnystream::own_guid((string) ($data['videourl'] ?? '')) === null~;
    $to = q~                && false~;
}
s/\Q$from\E/$to/;
