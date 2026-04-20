<?php
require 'vendor/autoload.php';

use Kopokopo\SDK\K2;

// Do not hard code these values
$options = [
  'clientId' => '0QjXZE7frxtY2phsaib66PVNFGL22Qdd_IPMr8Y_7wg', 
  'clientSecret' => 'tE6Y_d93KVv8qNZVD2EGbq9liGWfQkZKagOQ9g-gI7k',
  'apiKey' => 'UnlYgkDm2fpvbIpNpTJiafLxv_seh5LK-W0kI3qPjoU',
  'baseUrl' => 'https://sandbox.kopokopo.com'
];

$K2 = new K2($options);

function get_token($K2)
{
	// Get one of the services
	$tokens = $K2->TokenService();

	// Use the service
	$token = $tokens->getToken();
	return $token['data']['accessToken'] ? $token['data']['accessToken'] : null;
}

function initiateK2StkPush($K2, $amount, $phone, $ticketId, $accessToken) {
    $stk = $K2->StkService();
    
    $data = [
    	'accessToken' => get_token($K2),
        'paymentChannel' => 'M-PESA STK PUSH',
        'tillNumber' => 'K123456', // Your K2 Till Number
        'phoneNumber' => '+' . $phone, // Format: +2547XXXXXXXX
        'subscriber' => [
            'first_name' => 'Customer',
            'last_name' => 'Ticket' . $ticketId,
            
            'email' => 'customer@example.com'
        ],
        'currency' => 'KES',
        'amount' => $amount,
        'metadata' => [
            'ticket_id' => $ticketId,
            'reason' => 'Restaurant Bill'
        ],
        'callbackUrl' => 'https://quadrantsoftwares.com/hog/index.php/api/k2_callback'
    ];

    $result = $stk->initiateIncomingPayment($data);
    return $result;
}

if(isset($_GET['action']) && $_GET['action'] == 'stk') {
	$amt = $_REQUEST['amount'];
	$phone = $_REQUEST['phone'];
	$ticketId = $_REQUEST['ticket_id'];
	$token = get_token($K2);
	$result = initiateK2StkPush($K2, $amt, $phone, $ticketId, $token);
	// print_r($result);

	$ch = curl_init("{$result['location']}");
	curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
	if( ! $result = curl_exec($ch))
	    {
	        print_r(curl_error($ch));
	    }
	    curl_close($ch);
	echo json_encode($result);
}