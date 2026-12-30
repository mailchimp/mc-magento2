/**
 * Ebizmarts_MailChimp — keeps Mailchimp's site script from tracking a store
 * view whose Pixel is set to No.
 *
 * Mailchimp turns the Pixel on per connected site, and several store views can
 * share one. The site script then starts the Pixel on every page of all of
 * them. Mailchimp's script reads this flag when it starts the Pixel and sends
 * nothing on its own when it is set, while the rest of the script (popups)
 * runs as usual.
 *
 * Loaded by the mailchimp.block.mcjs block right before the site script, and
 * only on a store view set to No. A file of ours rather than an inline script,
 * so a strict Content Security Policy allows it.
 */
window.disable_mailchimp_pixel_autotrack = true;
