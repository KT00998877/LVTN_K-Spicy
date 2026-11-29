<?php

namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

class CustomerOrderUpdated implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public int $customerId, public int $orderId) {}

    public function broadcastOn(): array
    {
        return [new PrivateChannel('customer.'.$this->customerId)];
    }

    public function broadcastAs(): string
    {
        return 'customer.order.updated';
    }

    public function broadcastWith(): array
    {
        return ['order_id' => $this->orderId];
    }
}
