'use strict';

SwaggerUIBundle({
    url: 'openapi.json',
    dom_id: '#docs',
    // Do not send the API description to the online validator.
    validatorUrl: null,
});
