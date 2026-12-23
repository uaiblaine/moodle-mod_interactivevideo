# UM_install_declares_no_index: install.xml forgets the log's time index.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        <INDEX NAME="timemodifiedid" UNIQUE="false" FIELDS="timemodified, id" COMMENT="Incremental reconciler: keyset walk of activity since the watermark"/>
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
