/* Topic views were buffered but never added to the topic counter. Add what piled up, then empty the buffer. */
UPDATE cp_forum_topics t JOIN (SELECT topic_id, COUNT(*) AS c FROM cp_forum_topic_view_buffer GROUP BY topic_id) b ON b.topic_id = t.id SET t.view_count = t.view_count + b.c, t.updated_at = t.updated_at;
DELETE FROM cp_forum_topic_view_buffer;
