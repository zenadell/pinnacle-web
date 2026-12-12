<?php

namespace App\Services\SMS;


use Plivo\Resources\PHLO\PhloRestClient;
use Plivo\Exceptions\PlivoRestException;
use Illuminate\Support\Facades\Log;

class PlivoService
{
    protected $client;
    protected $phlo;

    public function getConnection()
    {
        $this->client = new PhloRestClient(getenv('PLIVO_AUTH_ID'), getenv('PLIVO_AUTH_TOKEN'));
        $this->phlo = $this->client->phlo->get(getenv('PLIVO_ID'));
        return $this;
    }

    public function sendMessage($destination, $message)
    {
        try {
            $response = $this->phlo->run(["From" => "<sender_id>", "To" => "<destination_number>"]);
            return $response;
        } catch (PlivoRestException $exception) {
            Log::warning('Plivo message delivery failed.', [
                'exception' => $exception::class,
                'code' => $exception->getCode(),
            ]);
            return ['error' => 'Message delivery failed.', 'code' => $exception->getCode()];
        }

    }
}

