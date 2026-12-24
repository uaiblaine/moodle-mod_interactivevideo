# IA09_FAILED_CONTENT_SILENT: A card whose content failed stays empty.
BEGIN {
    $from = q~            await this.showContentError(annotation, () => this.presentContent(annotation, ...args));
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
