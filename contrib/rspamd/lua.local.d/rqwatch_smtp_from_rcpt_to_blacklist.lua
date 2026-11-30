local logger = require "rspamd_logger"
logger.infox("RQWATCH_SMTP_FROM_RCPT_TO_BLACKLIST loaded")

local function trim(s)
  return (s:gsub("^%s*(.-)%s*$", "%1"))
end

local from_to_map = rspamd_config:add_map{
  type = "set",
  description = "Blacklist SMTP From|To combinations",
  -- checked every 5 minutes, whatever map_watch_interval is: as often as
  -- contrib/maps-htaccess lets a map be fetched (its Expires) and as
  -- cron:updatemapfiles writes it
  url = { url = "http://127.0.0.1/maps/mail_from_rcpt_to_blacklist.txt", watch_interval = 300 }
}

rspamd_config:register_symbol{
  name = "RQWATCH_SMTP_FROM_RCPT_TO_BLACKLIST",
  callback = function(task)
    local from = task:get_from('smtp') -- SMTP only
    local rcpt = task:get_recipients('smtp') -- SMTP only

    if from and rcpt then
      -- Rspamd has one result for a message, shared by all its recipients: the
      -- symbol is inserted only when every recipient has an entry for the
      -- sender. One user's entry does not decide for the other recipients.
      local keys = {}

      for _, r in ipairs(rcpt) do
        local match = nil

        if r.addr then
          for _, f in ipairs(from) do
            if f.addr then
              local key = string.format("%s|%s", trim(f.addr:lower()), trim(r.addr:lower()))
              logger.infox(task, "RQWATCH_SMTP_FROM_RCPT_TO_BLACKLIST: checking key: %s", key)

              if from_to_map:get_key(key) then
                logger.infox(task, "RQWATCH_SMTP_FROM_RCPT_TO_BLACKLIST: Match for key: %s", key)
                match = key
                break
              else
                logger.infox(task, "RQWATCH_SMTP_FROM_RCPT_TO_BLACKLIST: No match for key: %s", key)
              end
            else
              logger.infox(task, "RQWATCH_SMTP_FROM_RCPT_TO_BLACKLIST: Missing from or to addr")
            end
          end
        else
          logger.infox(task, "RQWATCH_SMTP_FROM_RCPT_TO_BLACKLIST: Missing from or to addr")
        end

        if not match then
          logger.infox(task, "RQWATCH_SMTP_FROM_RCPT_TO_BLACKLIST: not every recipient has an entry: not applied")
          return false
        end

        keys[#keys + 1] = match
      end

      if #keys > 0 then
        task:insert_result("RQWATCH_SMTP_FROM_RCPT_TO_BLACKLIST", 1.0, keys)
        return true
      end
    else
      logger.infox(task, "RQWATCH_SMTP_FROM_RCPT_TO_BLACKLIST: Missing from or to")
    end

    return false
  end,
  priority = 10,
  type = "normal",
  score = 1.0, -- Metric score
}
