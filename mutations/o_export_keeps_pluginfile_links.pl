# O_export_keeps_pluginfile_links: Export the log text with its @@PLUGINFILE@@ links unrewritten.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~                $texts[$area] = $data->{$area} === null ? null : $writer->rewrite_pluginfile_urls(~;
    $to = q~                $texts[$area] = $data->{$area} === null ? null : $data->{$area} ?? $writer->rewrite_pluginfile_urls(~;
}
s/\Q$from\E/$to/;
