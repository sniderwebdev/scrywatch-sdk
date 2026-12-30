package scrywatch

import (
	"context"
	"errors"
	"sync"
)

const asyncQueueSize = 1000

// ErrQueueFull is returned by AsyncSender.Send when events are arriving faster
// than they can be delivered. The events that did not fit are dropped.
var ErrQueueFull = errors.New("scrywatch: queue full, events dropped")

// ErrClosed is returned by AsyncSender.Send after Close.
var ErrClosed = errors.New("scrywatch: sender closed")

// AsyncSender queues events and delivers them from a background goroutine, so
// logging never waits for the network. Call Close before the program exits to
// deliver what is still queued.
type AsyncSender struct {
	client *Client
	queue  chan LogEvent
	done   chan struct{}
	ctx    context.Context
	cancel context.CancelFunc

	mu     sync.RWMutex
	closed bool
}

// NewAsyncSender starts a background sender that delivers through client.
func NewAsyncSender(client *Client) *AsyncSender {
	ctx, cancel := context.WithCancel(context.Background())
	s := &AsyncSender{
		client: client,
		queue:  make(chan LogEvent, asyncQueueSize),
		done:   make(chan struct{}),
		ctx:    ctx,
		cancel: cancel,
	}
	go s.run()
	return s
}

// Send queues events and returns immediately. The context is not used for
// delivery, so events survive the request that produced them.
func (s *AsyncSender) Send(_ context.Context, events []LogEvent) error {
	s.mu.RLock()
	defer s.mu.RUnlock()
	if s.closed {
		return ErrClosed
	}
	for _, e := range events {
		select {
		case s.queue <- e:
		default:
			return ErrQueueFull
		}
	}
	return nil
}

// Close stops accepting events and waits until the queue has been delivered or
// ctx is done, in which case the remaining events are dropped.
func (s *AsyncSender) Close(ctx context.Context) error {
	s.mu.Lock()
	if !s.closed {
		s.closed = true
		close(s.queue)
	}
	s.mu.Unlock()

	select {
	case <-s.done:
		return nil
	case <-ctx.Done():
		s.cancel()
		return ctx.Err()
	}
}

func (s *AsyncSender) run() {
	defer close(s.done)
	defer s.cancel()
	for first := range s.queue {
		batch := []LogEvent{first}
	fill:
		for len(batch) < maxBatch {
			select {
			case e, ok := <-s.queue:
				if !ok {
					break fill
				}
				batch = append(batch, e)
			default:
				break fill
			}
		}
		// Send already retries. After that the batch is dropped, since the host
		// program has no use for a logging error.
		_ = s.client.Send(s.ctx, batch)
	}
}
