# IA02_INTERFACE_NOT_REGISTERED: The content types of other plugins find no jQuery interface.
BEGIN {
    $from = q~        $.fn[name] = Plugin.jQueryInterface;~;
    $to = q~        $.fn[name] = () => null;~;
}
s/\Q$from\E/$to/;
