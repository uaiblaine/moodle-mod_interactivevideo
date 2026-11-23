# FSN_IMPORT_OPTION_MARKUP: the import dialogue writes an activity name into option markup again.
BEGIN {
    $from = q~                            const option = new Option(name, cm.id);~;
    $to = q~                            const option = $(`<option value="${cm.id}">${cm.name}</option>`)[0];~;
}
s/\Q$from\E/$to/;
