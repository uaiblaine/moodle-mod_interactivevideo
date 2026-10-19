# RTX_client_url_kept: the object URL, and the file it holds, outlive the download.
BEGIN {
    $from = q~setTimeout(() => URL.revokeObjectURL(url), REVOKE_DELAY_MS);~;
    $to = q~~;
}
s/\Q$from\E/$to/;
