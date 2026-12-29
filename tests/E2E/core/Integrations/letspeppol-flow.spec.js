/**
 * Browser coverage for the LetsPeppol e-invoice provider flow.
 * Mirrors tests/Feature/Core/LetsPeppolFlowTest.php via the shared einvoiceFlowSuite.
 */

import { einvoiceFlowSuite } from '../../support/einvoice-flow.js';

einvoiceFlowSuite({
  provider: 'letspeppol',
  driver: 'letspeppol',
  endpointField: 'invoice_endpoint',
  editFormFields: ['client_id'],
  credMarker: 'prod-client-id',
  payload: {
    label: 'LetsPeppol',
    enabled: '0',
    auth_type: 'oauth2',
    client_id: 'prod-client-id',
    client_secret: 'prod-secret',
  },
});
