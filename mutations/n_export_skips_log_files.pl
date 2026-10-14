# N_export_skips_log_files: Export the log rows without their files.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~                $writer->export_area_files(['log', $data->id, $area], 'mod_interactivevideo', $area, $data->id);
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
