<section class="content-header">
    <h1><i class="fa fa-envelope-o"></i> Mailbox <small>New message</small></h1>
</section>

<section class="content">
    <?php if ($error) { ?>
        <div class="alert alert-danger"><i class="fa fa-ban"></i> <?php echo HTML::chars($error); ?></div>
    <?php } ?>

    <div class="mb-wrap">
        <?php echo View::factory('templates/mailbox/_nav')->set('folder', ''); ?>

        <div class="mb-main">
            <form method="post" action="<?php echo URL::site('mailbox/send'); ?>" enctype="multipart/form-data" style="padding: 16px 24px;">
                <input type="hidden" name="csrf" value="<?php echo Security::token(); ?>">
                <input type="hidden" name="in_reply_to" value="<?php echo HTML::chars($form['in_reply_to']); ?>">
                <input type="hidden" name="references" value="<?php echo HTML::chars($form['references']); ?>">
                <input type="hidden" name="is_html" id="mb-is-html" value="<?php echo $form['is_html'] ? '1' : ''; ?>">
                <input type="hidden" name="txt_name" id="mb-txt-name" value="<?php echo HTML::chars($form['txt_name']); ?>">

                <?php if ($form['in_reply_to'] === '') { ?>
                    <div class="well well-sm" id="mb-template">
                        <div class="row">
                            <div class="col-sm-4 form-group">
                                <label>Request type <small class="text-muted">(optional)</small></label>
                                <select class="form-control" data-field="request_type">
                                    <option value="">No template</option>
                                    <?php foreach (Helpers_MailTemplate::$types as $id => $name) { ?>
                                        <option value="<?php echo $id; ?>"><?php echo HTML::chars($name); ?></option>
                                    <?php } ?>
                                </select>
                            </div>
                            <div class="col-sm-4 form-group">
                                <label>Company</label>
                                <select class="form-control" data-field="company_name">
                                    <option value="">Select company</option>
                                    <?php foreach (Helpers_BulkRequest::$TELCO_NAMES as $id => $name) { ?>
                                        <option value="<?php echo $id; ?>"><?php echo HTML::chars($name); ?></option>
                                    <?php } ?>
                                </select>
                            </div>
                            <div class="col-sm-2 form-group mb-dates" style="display:none;">
                                <label>Date from</label>
                                <input type="date" class="form-control" data-field="start_date">
                            </div>
                            <div class="col-sm-2 form-group mb-dates" style="display:none;">
                                <label>Date to</label>
                                <input type="date" class="form-control" data-field="end_date">
                            </div>
                        </div>
                        <label>Numbers <small class="text-muted">(mobile, IMEI or CNIC; one per line or comma separated)</small></label>
                        <textarea class="form-control" rows="3" data-field="numbers"></textarea>
                        <div class="alert alert-info" id="mb-template-loading" role="status" style="display:none; margin:8px 0;">
                            <i class="fa fa-spinner fa-spin"></i> Preparing the email format, please wait...
                        </div>
                        <div class="text-danger" id="mb-template-errors" style="margin-top:6px;"></div>
                        <small class="text-muted">Formats the email only. No request is created in DRAMS, so it will not appear in Request Status.</small>
                    </div>
                <?php } ?>

                <div class="form-group">
                    <label>Requested By <small class="text-muted">(optional, shown in the Sent Log, not in the email)</small></label>
                    <input type="text" name="rqtbyname" id="mb-rqtby" class="form-control" maxlength="250" autocomplete="off" list="mb-rqtby-list" value="<?php echo HTML::chars($form['rqtbyname']); ?>" placeholder="Name">
                    <datalist id="mb-rqtby-list"></datalist>
                </div>
                <div class="form-group">
                    <label>To</label>
                    <input type="text" name="to" class="form-control" required value="<?php echo HTML::chars($form['to']); ?>" placeholder="name@example.com, another@example.com">
                </div>
                <div class="form-group">
                    <label>Cc</label>
                    <input type="text" name="cc" class="form-control" value="<?php echo HTML::chars($form['cc']); ?>">
                </div>
                <div class="form-group">
                    <label>Subject</label>
                    <input type="text" name="subject" class="form-control" required value="<?php echo HTML::chars($form['subject']); ?>">
                </div>
                <div class="form-group">
                    <textarea name="body" id="mb-body-input" class="form-control" rows="16"><?php echo HTML::chars($form['body']); ?></textarea>
                    <div id="mb-body-html" class="form-control" contenteditable="true" style="display:none; height:auto; min-height:300px; overflow:auto;"></div>
                    <small class="text-info" id="mb-txt-note" style="display:none;"><i class="fa fa-paperclip"></i> Ufone format: this text will be sent as the attachment <b></b>.</small>
                </div>
                <div class="form-group">
                    <label><i class="fa fa-paperclip"></i> Attachments <small class="text-muted">(20 MB total)</small></label>
                    <input type="file" name="attachments[]" multiple>
                </div>

                <button type="submit" class="btn btn-primary" id="mb-send"><i class="fa fa-send"></i> Send</button>
                <a href="<?php echo URL::site('mailbox'); ?>" class="btn btn-default">Discard</a>
            </form>
        </div>
    </div>
</section>
<script>
    jQuery(function () {
        var body = document.getElementById('mb-body-input');
        // Replies start with a blank line above the quote; put the cursor there
        if (body.value.indexOf('\n\n') === 0 && jQuery('input[name=to]').val() !== '') {
            body.focus();
            body.setSelectionRange(0, 0);
        }
        var $ = jQuery, $html = $('#mb-body-html'), $box = $('#mb-template');
        var reference = 0, filled = '', latest = 0, timer = null;

        // Switches between the plain text box and the formatted (HTML) one
        function showHtml(html, txtName) {
            $html.html(html).show();
            $(body).hide();
            $('#mb-is-html').val('1');
            $('#mb-txt-name').val(txtName);
            $('#mb-txt-note').toggle(txtName !== '').find('b').text(txtName);
            filled = $html.html();
        }
        if ($('#mb-is-html').val() === '1') {
            showHtml(body.value, $('#mb-txt-name').val());
        }

        function value(field) {
            return $box.find('[data-field=' + field + ']').val() || '';
        }

        // Requested By suggestions
        var nameTimer = null;
        $('#mb-rqtby').on('input', function () {
            var term = $.trim(this.value);
            clearTimeout(nameTimer);
            nameTimer = setTimeout(function () {
                $.getJSON('<?php echo URL::site('mailbox/requested_by'); ?>', {term: term}, function (names) {
                    $('#mb-rqtby-list').empty().append($.map(names, function (name) {
                        return $('<option>').attr('value', name)[0];
                    }));
                });
            }, 250);
        });

        // While waiting, the message on screen is the old one: dim it and block Send
        function busy(on) {
            $('#mb-template-loading').toggle(on);
            $('#mb-send').prop('disabled', on);
            $html.add(body).css('opacity', on ? 0.4 : '');
        }

        function autofill() {
            var type = value('request_type'), data = {csrf: $('input[name=csrf]').val(), reference_id: reference};
            var run = ++latest;
            $('.mb-dates').toggle(type === '1' || type === '2');
            $('#mb-template-errors').empty();
            busy(false);
            if (!type || !value('company_name') || !$.trim(value('numbers'))) {
                return;
            }
            $box.find('[data-field]').each(function () {
                data[$(this).data('field')] = $(this).val();
            });
            busy(true);
            $.ajax({url: '<?php echo URL::site('mailbox/autofill'); ?>', type: 'POST', data: data, dataType: 'json', timeout: 60000}).done(function (res) {
                if (run !== latest) {
                    return; // an older reply arriving late
                }
                busy(false);
                if (res.errors.length) {
                    $.each(res.errors, function (i, message) {
                        $('#mb-template-errors').append($('<div>').text(message));
                    });
                    return;
                }
                var edited = $('#mb-is-html').val() === '1' ? $html.html() !== filled : $.trim(body.value) !== '';
                if (edited && !window.confirm('Replace the message you have typed with the template?')) {
                    return;
                }
                reference = res.reference_id;
                $('input[name=to]').val(res.to);
                $('input[name=subject]').val(res.subject);
                showHtml(res.body, res.txt_name);
            }).fail(function () {
                if (run !== latest) {
                    return;
                }
                busy(false);
                $('#mb-template-errors').text('Could not format this email. Please change a field to try again.');
            });
        }
        $box.on('change', 'select, input, textarea', function () {
            clearTimeout(timer);
            timer = setTimeout(autofill, 200);
        });

        jQuery('#mb-send').closest('form').on('submit', function () {
            if ($('#mb-is-html').val() === '1') {
                body.value = $html.html();
            }
            jQuery('#mb-send').prop('disabled', true).html('<i class="fa fa-spinner fa-spin"></i> Sending...');
        });
    });
</script>
