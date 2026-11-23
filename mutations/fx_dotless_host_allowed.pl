# FX_dotless_host_allowed: a host name without a dot passes the shape check.
BEGIN {
    $from = q~return str_contains($host, '.') && \core\ip_utils::is_domain_name($host);~;
    $to = q~return \core\ip_utils::is_domain_name($host);~;
}
s/\Q$from\E/$to/;
