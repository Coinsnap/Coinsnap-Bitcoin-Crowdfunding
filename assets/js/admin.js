(function ($) {
  // Wait until the DOM is fully loaded
  $(document).ready(function () {
    // The settings page is coinsnap-core's (its own script); this one serves the campaign screens.

    //  Crownfunding list
    function toggleDonorFields() {
                    if ($('input[name="coinsnap_bitcoin_crowdfunding_collect_donor_info"]').is(':checked')) {
                        $('#donor-info-fields').show();
                    } else {
                        $('#donor-info-fields').hide();
                    }
                }

    function toggleShoutoutShortcode() {
                    if ($('input[name="coinsnap_bitcoin_crowdfunding_shoutout"]').is(':checked')) {
                        $('#shoutout-shortcode-row').show();
                    } else {
                        $('#shoutout-shortcode-row').hide();
                    }
                }

    $('input[name="coinsnap_bitcoin_crowdfunding_collect_donor_info"]').change(toggleDonorFields);
    $('input[name="coinsnap_bitcoin_crowdfunding_shoutout"]').change(toggleShoutoutShortcode);

    toggleDonorFields();
    toggleShoutoutShortcode();
    
    if($('#coinsnap_bitcoin_crowdfunding_default_currency').length){
        
        setStep();
        $('#coinsnap_bitcoin_crowdfunding_default_currency').change(
            function(){
                setStep();
            }    
        );
        
    }
    
    if($('.coinsnapConnectionStatus').length){
        
        
        let ajaxurl = coinsnap_bitcoin_crowdfunding_ajax.ajax_url;
        let data = {
            action: 'coinsnap_bitcoin_crowdfunding_connection_handler',
            apiNonce: coinsnap_bitcoin_crowdfunding_ajax.nonce,
            apiPost: coinsnap_bitcoin_crowdfunding_ajax.post
        };

        jQuery.post( ajaxurl, data, function( response ){

            connectionCheckResponse = $.parseJSON(response);
            let resultClass = (connectionCheckResponse.result === true)? 'success' : 'error';
            $('.coinsnapConnectionStatus').html('<span class="'+resultClass+'">'+ connectionCheckResponse.message +'</span>');
            
        });
    }
    
  });
  
  function setStep(){
        let step = 0.01;
        let currency = $('#coinsnap_bitcoin_crowdfunding_default_currency').val();
        if(currency === 'RUB' || currency === 'JPY' || currency === 'SATS'){
            step = 1;
        }
        $('.coinsnap_bitcoin_crowdfunding_amount').attr('step', step);
    }
  
})(jQuery);
