<?php

namespace Laravel\Horizon;

class LuaScripts
{
    /**
     * Remove one exact payload from a queue before it is reserved.
     *
     * KEYS[1] - The ready queue list
     * KEYS[2] - The delayed queue sorted set
     * KEYS[3] - The ready queue notification list
     * ARGV[1] - The exact serialized payload
     *
     * @return string
     */
    public static function cancelPending()
    {
        return <<<'LUA'
            local removed = redis.call('lrem', KEYS[1], 1, ARGV[1])

            if removed == 1 then
                redis.call('lpop', KEYS[3])
                return 1
            end

            removed = redis.call('zrem', KEYS[2], ARGV[1])

            if removed == 1 then
                return 2
            end

            return 0
LUA;
    }

    /**
     * Get the Lua script for moving a ready or delayed job into a parking list.
     *
     * Removal and parking happen in one step, so a job can never be lost
     * between leaving the queue and arriving in the parking list.
     *
     * KEYS[1] - The ready queue list
     * KEYS[2] - The delayed queue sorted set
     * KEYS[3] - The ready queue notification list
     * KEYS[4] - The parking list
     * ARGV[1] - The exact serialized payload
     *
     * @return string
     */
    public static function parkPending()
    {
        return <<<'LUA'
            local removed = redis.call('lrem', KEYS[1], 1, ARGV[1])

            if removed == 1 then
                redis.call('lpop', KEYS[3])
                redis.call('rpush', KEYS[4], cjson.encode({payload = ARGV[1]}))
                return 1
            end

            local score = redis.call('zscore', KEYS[2], ARGV[1])

            if score and redis.call('zrem', KEYS[2], ARGV[1]) == 1 then
                redis.call('rpush', KEYS[4], cjson.encode({payload = ARGV[1], available_at = tonumber(score)}))
                return 2
            end

            return 0
LUA;
    }

    /**
     * Get the Lua script for moving a reserved job into a parking list.
     *
     * The original payload is parked, not the reserved copy, so the attempt
     * the reservation counted is given back.
     *
     * KEYS[1] - The reserved queue sorted set
     * KEYS[2] - The parking list
     * ARGV[1] - The reserved payload
     * ARGV[2] - The original payload
     *
     * @return string
     */
    public static function parkReserved()
    {
        return <<<'LUA'
            if redis.call('zrem', KEYS[1], ARGV[1]) == 1 then
                redis.call('rpush', KEYS[2], cjson.encode({payload = ARGV[2]}))
                return 1
            end

            return 0
LUA;
    }

    /**
     * Get the Lua script for moving every parked job back onto its queue.
     *
     * Jobs that were delayed when parked return to the delayed set with their
     * original availability, so a resume never runs them early.
     *
     * KEYS[1] - The ready queue list
     * KEYS[2] - The delayed queue sorted set
     * KEYS[3] - The ready queue notification list
     * KEYS[4] - The parking list
     *
     * @return string
     */
    public static function unparkAll()
    {
        return <<<'LUA'
            local payloads = {}

            while true do
                local entry = redis.call('lpop', KEYS[4])

                if not entry then
                    break
                end

                local job = cjson.decode(entry)

                if job.available_at then
                    redis.call('zadd', KEYS[2], job.available_at, job.payload)
                else
                    redis.call('rpush', KEYS[1], job.payload)
                    redis.call('rpush', KEYS[3], 1)
                end

                table.insert(payloads, job.payload)
            end

            return payloads
LUA;
    }

    /**
     * Update the metrics for a job.
     *
     * KEYS[1] - The name of the key being updated
     * KEYS[2] - The name of the key of the metrics group
     * ARGV[1] - The runtime in milliseconds of the current job
     *
     * @return string
     */
    public static function updateMetrics()
    {
        return <<<'LUA'
            redis.call('hsetnx', KEYS[1], 'throughput', 0)
            
            redis.call('sadd', KEYS[2], KEYS[1])
            
            local hash = redis.call('hmget', KEYS[1], 'throughput', 'runtime')

            local throughput = hash[1] + 1
            local runtime = 0

            if hash[2] then
                runtime = ((hash[1] * tonumber(hash[2])) + tonumber(ARGV[1])) / throughput
            else
                runtime = tonumber(ARGV[1])
            end

            redis.call('hmset', KEYS[1], 'throughput', throughput, 'runtime', runtime)
LUA;
    }

    /**
     * Get the Lua script for purging recent and pending jobs off of the queue.
     *
     * KEYS[1] - The name of the recent jobs sorted set
     * KEYS[2] - The name of the pending jobs sorted set
     * ARGV[1] - The prefix of the Horizon keys
     * ARGV[2] - The name of the queue to purge
     *
     * @return string
     */
    public static function purge()
    {
        return <<<'LUA'
            local count = 0
            local cursor = ARGV[3]

            -- Iterate over the recent jobs sorted set
            local scanner = redis.call('zscan', KEYS[1], cursor)
            cursor = scanner[1]

            for i = 1, #scanner[2], 2 do
                local jobid = scanner[2][i]
                local hashkey = ARGV[1] .. jobid
                local job = redis.call('hmget', hashkey, 'status', 'queue')

                -- Delete the pending / reserved jobs in the given queue
                if((job[1] == 'reserved' or job[1] == 'pending') and job[2] == ARGV[2]) then
                    redis.call('zrem', KEYS[1], jobid)
                    redis.call('zrem', KEYS[2], jobid)
                    redis.call('del', hashkey)
                    count = count + 1
                end
            end

            return {count, cursor}
LUA;
    }
}
