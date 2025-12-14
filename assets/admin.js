jQuery(document).ready(function($) {
    // Test connection
    $('#aagaard-test-connection').on('click', function() {
        var button = $(this);
        var resultDiv = $('#aagaard-test-result');

        button.prop('disabled', true).text('Testing...');
        resultDiv.html('');

        $.ajax({
            url: aagaardAPI.ajaxurl,
            type: 'POST',
            data: {
                action: 'aagaard_test_connection',
                nonce: aagaardAPI.nonce
            },
            success: function(response) {
                if (response.success) {
                    resultDiv.html('<div class="notice notice-success"><p><strong>Success!</strong> ' + response.data + '</p></div>');
                    setTimeout(function() {
                        location.reload();
                    }, 2000);
                } else {
                    resultDiv.html('<div class="notice notice-error"><p><strong>Error:</strong> ' + response.data + '</p></div>');
                }
            },
            error: function(xhr, status, error) {
                resultDiv.html('<div class="notice notice-error"><p><strong>Connection Failed:</strong> ' + error + '</p></div>');
            },
            complete: function() {
                button.prop('disabled', false).text('Test API Connection');
            }
        });
    });

    // Clear token
    $('#aagaard-clear-token').on('click', function() {
        if (!confirm('Are you sure you want to clear the cached token? A new token will be generated on the next API request.')) {
            return;
        }

        var button = $(this);
        var resultDiv = $('#aagaard-test-result');

        button.prop('disabled', true).text('Clearing...');
        resultDiv.html('');

        $.ajax({
            url: aagaardAPI.ajaxurl,
            type: 'POST',
            data: {
                action: 'aagaard_clear_token',
                nonce: aagaardAPI.nonce
            },
            success: function(response) {
                if (response.success) {
                    resultDiv.html('<div class="notice notice-success"><p>' + response.data + '</p></div>');
                    setTimeout(function() {
                        location.reload();
                    }, 1500);
                } else {
                    resultDiv.html('<div class="notice notice-error"><p><strong>Error:</strong> ' + response.data + '</p></div>');
                    button.prop('disabled', false).text('Clear Cached Token');
                }
            },
            error: function(xhr, status, error) {
                resultDiv.html('<div class="notice notice-error"><p><strong>Failed:</strong> ' + error + '</p></div>');
                button.prop('disabled', false).text('Clear Cached Token');
            }
        });
    });
});