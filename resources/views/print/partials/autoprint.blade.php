{{--
    Printing the moment a sale is saved — PROJECT_DOC Section 9b, *A sale's
    receipt on an 80mm roll*, Soran, 2026-12-19: Settings decides.

    No hidden frame: every page refuses to be framed, and that stays. The
    receipt itself opens the print window, and when printing ends — printed or
    cancelled — goes back to the sale's own page. `$back` is worked out on the
    server from the sale; nothing here reads an address from the query.

    @param  bool    $autoprint
    @param  string  $back
--}}
@if($autoprint ?? false)
    <script type="application/json" id="autoprint-back">{!! json_encode($back, JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
    <script>
        (() => {
            const back = JSON.parse(document.getElementById('autoprint-back').textContent);
            let gone = false;
            const leave = () => {
                if (gone) return;
                gone = true;
                window.location.replace(back);
            };

            window.addEventListener('afterprint', leave);
            window.addEventListener('load', () => window.print());
        })();
    </script>
@endif
