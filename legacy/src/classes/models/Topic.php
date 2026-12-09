<?php
// only process script if variable $allowed_include is set to 1, otherwise exit
// this prevents direct call of this script

if ($allowed_include == 1) {

} else {
  exit;
}



class Topic
{
  private $db;
  # deals with everything around the topic entity

  public function __construct($db, $crypt, $syslog)
  {
    // db = database class, crypt = crypt class, $syslog = system logger class
    $this->db = $db;
    $this->crypt = $crypt;
    $this->syslog = $syslog;
    $this->user = new User($db, $crypt, $syslog);
    $this->converters = new Converters($db); // load converters
  }// end function

  protected function buildCacheHash($key)
  {
    return md5($key);
  }

  public function getTopicOrderId($orderby)
  {
    # helper method => converts an int id to a db field name (for ordering)
    switch (intval($orderby)) {
      case 1:
        return "id";
      case 2:
        return "status";
      case 3:
        return "creator_id";
      case 4:
        return "created";
      case 5:
        return "name";
      case 6:
        return "description_public";
      case 7:
        return "description_internal";
      case 8:
        return "room_id";
      case 9:
        return "phase_id";
      case 10:
        return "phase_duration_0";
      case 11:
        return "phase_duration_1";
      case 12:
        return "phase_duration_2";
      case 13:
        return "phase_duration_3";
      case 14:
        return "phase_duration_4";
      default:
        return "last_update";
    }
  }// end function

  public function validSearchField($search_field)
  {
    # helper method => defines valied db field name (for filtering)
    return in_array($search_field, [
      "name",
      "description_public",
      "description_internal"
    ]);
  }


  public function getTopicsByPhase($phase_id, $offset = 0, $limit = 0, $orderby = 0, $asc = 0, $status = 1, $room_id = 0)
  {
    // returns topics by phase
    // phase_id is the id of the phase 0 = wild ideas 10 = discussion 20 = approval 30 = voting 40 = implementation
    // room_id = 0 means all rooms or specify a certain room

    //sanitize
    $phase_id = intval($phase_id);
    $room_id = $this->converters->checkRoomId($room_id);

    return $this->getTopics($offset, $limit, $orderby, $asc, "", $room_id, $phase_id, $status);
  }

  public function getTopicPhase($topic_id)
  {
    // returns the phase of the topic
    $topic_id = $this->converters->checkTopicId($topic_id); // autoconvert id

    $ret_value = $this->getTopicBaseData($topic_id);
    if ($ret_value['success']) {
      $returnvalue['success'] = true; // set return value to false
      $returnvalue['error_code'] = 0; // error code
      $returnvalue['data'] = $ret_value['data']['phase_id']; // returned data
      $returnvalue['count'] = 1; // returned count of datasets

      return $returnvalue;

    } else {
      $returnvalue['success'] = false; // set return value to false
      $returnvalue['error_code'] = $ret_value['error_code']; // error code
      $returnvalue['data'] = false; // returned data
      $returnvalue['count'] = 0; // returned count of datasets

      return $returnvalue;
    }
  } // end function

  public function getRoom($topic_id)
  {
    $topic_id = $this->converters->checkTopicId($topic_id); // checks id and converts id to db id if necessary (when hash id was passed)
    $stmt = $this->db->query('SELECT ' . $this->db->au_rooms . '.hash_id FROM '  . $this->db->au_rooms . ' LEFT JOIN ' . $this->db->au_topics . ' ON ' . $this->db->au_topics . '.room_id = ' . $this->db->au_rooms . '.id  WHERE ' . $this->db->au_topics . '.id = :id');
    $this->db->bind(':id', $topic_id); // bind topic id
    $topics = $this->db->resultSet();

    if (count($topics) > 0) {
      return $topics[0]['hash_id'];
    } else {
      return false;
    }
  }

  public function getTopicBaseData($topic_id)
  {
    /* returns topic base data for a specified db id */
    $topic_id = $this->converters->checkTopicId($topic_id); // checks id and converts id to db id if necessary (when hash id was passed)

    $stmt = $this->db->query('SELECT ' . $this->db->au_topics . '.phase_duration_0, ' . $this->db->au_topics . '.phase_duration_1, ' . $this->db->au_topics . '.phase_duration_2, ' . $this->db->au_topics . '.phase_duration_3, ' . $this->db->au_topics . '.phase_duration_4, ' . $this->db->au_topics . '.name, ' . $this->db->au_topics . '.id, ' . $this->db->au_topics . '.hash_id, ' . $this->db->au_topics . '.description_public, ' . $this->db->au_topics . '. room_id, ' . $this->db->au_rooms . '. hash_id as room_hash_id,  ' . $this->db->au_topics . '. phase_id, ' . $this->db->au_topics . '.phase_start, ' . $this->db->au_topics . '.last_update, ' . $this->db->au_topics . '.created FROM ' . $this->db->au_topics . ' LEFT JOIN ' . $this->db->au_rooms . ' ON ' . $this->db->au_topics . '.room_id = ' . $this->db->au_rooms . '.id  WHERE ' . $this->db->au_topics . '.id = :id');
    $this->db->bind(':id', $topic_id); // bind topic id
    $topics = $this->db->resultSet();
    if (count($topics) < 1) {
      $returnvalue['success'] = false; // set return value to false
      $returnvalue['error_code'] = 2; // error code - db error
      $returnvalue['data'] = false; // returned data
      $returnvalue['count'] = 0; // returned count of datasets

      return $returnvalue;
    } else {
      $returnvalue['success'] = true; // set return value to false
      $returnvalue['error_code'] = 0; // error code - db error
      $returnvalue['data'] = $topics[0]; // returned data
      $returnvalue['count'] = 1; // returned count of datasets

      return $returnvalue;

    }
  }// end function



  public function getTopics($offset, $limit, $orderby = 0, $asc = 0, $extra_where = "", $room_id = 0, $phase_id = -1, $status = 1, $search_field = "", $search_text = "", $type = -1, $user_id = -1)
  {
    /* returns topiclist (associative array) with start and limit provided
    if start and limit are set to 0, then the whole list is read (without limit)
    orderby is the field (int, see switch), defaults to last_update (0)
    asc (smallint), is either ascending (1) or descending (0), defaults to descending
    $status (int) 0=inactive, 1=active, 2=suspended, 3=archived, defaults to active (1)
    $user_id = id of user that is requesting the topics
    */
    $limit = intval($limit);
    $status = intval($status);

    // init vars
    $orderby_field = "";
    $asc_field = "";
    $extra_where = "";

    if ($room_id != 0) {
      //auto convert room id
      $room_id = $this->converters->checkRoomId($room_id);
    }

    // auto convert user id
    if ($user_id != -1) {
      $user_id = $this->converters->checkUserId($user_id);

      // check user level first
      $level_data = $this->user->getUserLevel($user_id);
      $level = intval($level_data['data']);

      error_log("DETECTED LEVEL (TOPIC) " . $level . " FOR USER: " . $user_id);
    }

    $limit_string = " LIMIT :offset , :limit ";
    $limit_active = true;

    // check if offset an limit are both set to 0, then show whole list (exclude limit clause)
    if ($offset == 0 && $limit == 0) {
      $limit_string = "";
      $limit_active = false;
    }

    if ($status > -1) {
      // check if a status was set (status > -1 default value)
      $extra_where .= " AND " . $this->db->au_topics . ".status = :status";
    }

    if ($type > -1) {
      // check if a type was set (type > -1 default value)
      $extra_where .= " AND " . $this->db->au_topics . ".type = " . $type;
    }

    if ($room_id == 0) {
      // if a room id is set then add to where clause
      // check user level first!
      if ($user_id > 0 && $level < 50) {
        // user is not super admin, restrict to rooms that the user is a member of = change clause
        $room_id = "SELECT room_id FROM " . $this->db->au_rel_rooms_users . " WHERE user_id = " . $user_id;
        $extra_where .= " AND " . $this->db->au_topics . ".room_id IN (" . $room_id . ")"; // get specific topics to a room
      }
    } else {
      $extra_where .= " AND " . $this->db->au_topics . ".room_id = " . $room_id; // get specific topics to a room
    }

    if ($phase_id > -1) {
      // if a room id is set then add to where clause
      $extra_where .= " AND " . $this->db->au_topics . ".phase_id = " . $phase_id; // get specific topics in a phase
    }

    $orderby_field = $this->getTopicOrderId($orderby);

    switch (intval($asc)) {
      case 0:
        $asc_field = "DESC";
        break;
      case 1:
        $asc_field = "ASC";
        break;
      default:
        $asc_field = "DESC";
    }

    $search_field_valid = false;
    $search_query = '';
    if ($search_field != "") {
      if ($this->validSearchField($search_field)) {
        $search_field_valid = true;
        $search_query = " AND " . $this->db->au_topics . "." . $search_field . " LIKE :search_text";
      }
    }

    $stmt = $this->db->query('SELECT count(' . $this->db->au_rel_topics_ideas . '.idea_id) as ideas_num, ' . $this->db->au_topics . '.name, ' . $this->db->au_topics . '.id, ' . $this->db->au_topics . '.hash_id, ' . $this->db->au_topics . '.description_public, ' . $this->db->au_topics . '. room_id, ' . $this->db->au_rooms . '. hash_id as room_hash_id, ' . $this->db->au_topics . '. phase_id, ' . $this->db->au_topics . '.phase_start, ' . $this->db->au_topics . '.status, ' . $this->db->au_topics . '.last_update, ' . $this->db->au_topics . '.phase_duration_0, ' . $this->db->au_topics . '.phase_duration_1, ' . $this->db->au_topics . '.phase_duration_2, ' . $this->db->au_topics . '.phase_duration_3, ' . $this->db->au_topics . '.phase_duration_4, ' . $this->db->au_topics . '.created FROM ' . $this->db->au_topics . ' LEFT JOIN ' . $this->db->au_rel_topics_ideas . ' ON ' . $this->db->au_rel_topics_ideas . '.topic_id = ' . $this->db->au_topics . '.id  LEFT JOIN ' . $this->db->au_rooms . ' ON ' . $this->db->au_topics . '.room_id = ' . $this->db->au_rooms . '.id WHERE ' . $this->db->au_topics . '.id > 0 ' . $extra_where . $search_query . ' GROUP BY ' . $this->db->au_topics . '.id ORDER BY ' . $orderby_field . ' ' . $asc_field . ' ' . $limit_string);
    if ($limit) {
      // only bind if limit is set
      $this->db->bind(':offset', $offset); // bind limit
      $this->db->bind(':limit', $limit); // bind limit
    }

    if ($search_field_valid) {
      $this->db->bind(':search_text', '%' . $search_text . '%');
    }

    if ($status > -1) {
      $this->db->bind(':status', $status); // bind status
    }

    $err = false;
    try {
      $topics = $this->db->resultSet();

    } catch (Exception $e) {
      //error_log('Error occurred while getting topics: ' . $e->getMessage()); // display error
      $err = true;
      $returnvalue['success'] = false; // set return value to false
      $returnvalue['error_code'] = 1; // error code - db error
      $returnvalue['data'] = $e; // returned data
      $returnvalue['count'] = 0; // returned count of datasets

      return $returnvalue;
    }

    if (count($topics) < 1) {
      $returnvalue['success'] = true; // set return value to false
      $returnvalue['error_code'] = 2; // error code - db error
      $returnvalue['data'] = false; // returned data
      $returnvalue['count'] = 0; // returned count of datasets

      return $returnvalue;
    } else {
      // determine total number of datasets without pagination limits
      // get count
      $total_datasets = count($topics);
      if ($limit_active && $total_datasets >= $limit) {
        // only newly calculate datasets if limits are active
        $total_datasets;
        $extra_where_for_count = 'id > 0' . ($status > -1 ? str_replace(':status', $status, $extra_where) : $extra_where) ;
        if ($search_field_valid) {
          $total_datasets = $this->converters->getTotalDatasets($this->db->au_topics, $extra_where_for_count, $search_field, $search_text);
        } else {
          $total_datasets = $this->converters->getTotalDatasets($this->db->au_topics, $extra_where_for_count);
        }
      }
      $returnvalue['success'] = true; // set return value to false
      $returnvalue['error_code'] = 0; // error code - db error
      $returnvalue['data'] = $topics; // returned data
      $returnvalue['count'] = $total_datasets; // returned count of datasets

      return $returnvalue;

    }
  }// end function

  public function addTopic($name, $description_public, $description_internal = '', $status = 1, $order_importance = 10, $updater_id = 0, $room_id = 0, $wild_ideas_enabled = 1, $phase_id = -1, $phase_duration_0 = -1, $phase_duration_1 = -1, $phase_duration_2 = -1, $phase_duration_3 = -1, $phase_duration_4 = -1)
  {
    /* adds a new topic and returns insert id (topic id) if successful, accepts the above parameters
     name = name of the topic, description_internal = shown only to admins for internal use
     desciption_public = shown in frontend, order_importance = order bias for sorting in the frontend
     status = status of inserted topic (0=inactive, 1=active, 2=suspended, 3=reported, 4=archived 5= in review)
     $wild_ideas_enabled =  users can post ideas =  0=disabled,1=enabled (default)

    */
    //sanitize the vars
    $updater_id = $this->converters->checkUserId($updater_id); // checks user id and converts user id to db user id if necessary (when user hash id was passed)
    $status = intval($status);
    $room_id = $this->converters->checkRoomId($room_id); // checks room_id id and converts room id to db room id if necessary (when room hash id was passed)

    $order_importance = intval($order_importance);
    $description_internal = trim($description_internal);
    $description_public = trim($description_public);

    // get phase global durations, if durations are set to -1 then get global config, 0 = phase deactivated
    $global_phase_durations = $this->converters->getGlobalPhaseDurations();

    // check if globals are fully set (all 5 phases)
    if ($global_phase_durations['success'] && intval($global_phase_durations['error_code']) == 0 && intval($global_phase_durations['count']) > 4) {
      // set topic specific durations
      $i = 0; // counter_var

      foreach ($global_phase_durations['data'] as $global_phase_duration) {

        $global_duration = $global_phase_duration['duration'];
        //echo ("<br>".$i." A specific: ".$specific_phase_duration." global: ".$global_duration);
        $specific_phase_duration = ${'phase_duration_' . $i};
        if (intval($specific_phase_duration) < 0) {
          // sepcific duration is not set, apply global duration
          ${$phase_duration_ . $i} = intval($global_duration);
        }
        $i++;
        if ($i > 5) {
          // safety
          break;
        }
      } // end foreach
    } else {
      // set rescue fallback defaults if necessary (db global values not set)
      for ($i = 0; $i < 5; $i++) {
        $specific_phase_duration = ${'phase_duration_' . $i};
        if ($specific_phase_duration < 0) {
          // sepcific duration is not set, apply global duration
          ${'phase_duration_' . $i} = $this->converters->global_default_phase_duration; // default duration value for every phase if globals are not set
        }
      } // end foreach
    }


    // phase_start marks when the current phase began; set to creation time so the
    // initial phase countdown starts now (see editTopic/setTopicProperty for resets)
    $stmt = $this->db->query('INSERT INTO ' . $this->db->au_topics . ' (phase_id, phase_start, phase_duration_0, phase_duration_1, phase_duration_2, phase_duration_3, phase_duration_4, name, description_internal, description_public, status, hash_id, created, last_update, updater_id, order_importance, room_id) VALUES (:phase_id, NOW(), :phase_duration_0, :phase_duration_1, :phase_duration_2, :phase_duration_3, :phase_duration_4, :name, :description_internal, :description_public, :status, :hash_id, NOW(), NOW(), :updater_id, :order_importance, :room_id)');
    // bind all VALUES

    $this->db->bind(':name', $this->crypt->encrypt($name));
    $this->db->bind(':status', $status);
    $this->db->bind(':phase_id', $phase_id);
    $this->db->bind(':phase_duration_0', $phase_duration_0);
    $this->db->bind(':phase_duration_1', $phase_duration_1);
    $this->db->bind(':phase_duration_2', $phase_duration_2);
    $this->db->bind(':phase_duration_3', $phase_duration_3);
    $this->db->bind(':phase_duration_4', $phase_duration_4);
    $this->db->bind(':description_public', $this->crypt->encrypt($description_public));
    $this->db->bind(':description_internal', $this->crypt->encrypt($description_internal));
    $this->db->bind(':room_id', $room_id);
    // generate unique hash for this topic
    $testrand = rand(100, 10000000);
    $appendix = microtime(true) . $testrand;
    $hash_id = md5($name . $appendix); // create hash id for this topic
    $this->db->bind(':hash_id', $hash_id);
    $this->db->bind(':order_importance', $order_importance); // order parameter
    $this->db->bind(':updater_id', $updater_id); // id of the user doing the update (i.e. admin)

    $err = false; // set error variable to false

    try {
      $action = $this->db->execute(); // do the query

    } catch (Exception $e) {

      $err = true;
    }

    $insertid = intval($this->db->lastInsertId());

    $data = []; # init return array

    # set output array
    $data['insert_id'] = $insertid;
    $data['hash_id'] = $hash_id;

    if (!$err) {
      $this->syslog->addSystemEvent(0, "Added new topic (#" . $insertid . ") " . $name, 0, "", 1);
      $returnvalue['success'] = true; // set return value to false
      $returnvalue['error_code'] = 0; // error code - db error
      $returnvalue['data'] = $data; // returned data
      $returnvalue['count'] = 1; // returned count of datasets

      return $returnvalue;


    } else {
      //$this->syslog->addSystemEvent(1, "Error adding topic ".$name, 0, "", 1);
      $returnvalue['success'] = false; // set return value to false
      $returnvalue['error_code'] = 1; // error code - db error
      $returnvalue['data'] = false; // returned data
      $returnvalue['count'] = 0; // returned count of datasets

      return $returnvalue;
    }


  }// end function

  public function editTopic($name, $description_public, $topic_id, $description_internal = '', $status = 1, $order_importance = 10, $updater_id = 0, $room_id = 0, $wild_ideas_enabled = 1, $phase_id = -1, $phase_duration_0 = -1, $phase_duration_1 = -1, $phase_duration_2 = -1, $phase_duration_3 = -1, $phase_duration_4 = -1)
  {
    /* edits a topic and returns insert id (topic id) if successful, accepts the above parameters
     name = name of the topic, description_internal = shown only to admins for internal use
     desciption_public = shown in frontend, order_importance = order bias for sorting in the frontend
     status = status of inserted topic (0=inactive, 1=active, 2=suspended, 3=reported, 4=archived 5= in review)
     $wild_ideas_enabled =  users can post ideas =  0=disabled,1=enabled (default)

    */
    //sanitize the vars
    $topic_id = $this->converters->checkTopicId($topic_id); // autoconvert id
    $updater_id = $this->converters->checkUserId($updater_id); // checks user id and converts user id to db user id if necessary (when user hash id was passed)
    $status = intval($status);
    $room_id = $this->converters->checkRoomId($room_id); // checks room_id id and converts room id to db room id if necessary (when room hash id was passed)

    $order_importance = intval($order_importance);
    $description_internal = trim($description_internal);
    $description_public = trim($description_public);

    $extra_query = "";

    if ($phase_id > -1) {
      $extra_query = $extra_query . ", phase_id = :phase_id";

      // Only reset the phase countdown when the phase actually changes. A plain
      // edit (e.g. description) re-sends the same phase_id and must NOT reset it,
      // otherwise the remaining duration would be recomputed from scratch.
      $current_phase = $this->getTopicPhase($topic_id);
      $current_phase_id = ($current_phase['success'] && $current_phase['data'] !== false)
        ? intval($current_phase['data'])
        : -1;
      if (intval($phase_id) !== $current_phase_id) {
        $extra_query = $extra_query . ", phase_start = NOW()";
      }
    }

    if ($room_id > 0) {
      $extra_query = $extra_query . ", room_id = :room_id";
    }

    // get phase global durations, if durations are set to -1 then get global config, 0 = phase deactivated
    $global_phase_durations = $this->converters->getGlobalPhaseDurations();

    // check if globals are fully set (all 5 phases)
    if ($global_phase_durations['success'] && intval($global_phase_durations['error_code']) == 0 && intval($global_phase_durations['count']) > 4) {
      // set topic specific durations
      $i = 0; // counter_var

      foreach ($global_phase_durations['data'] as $global_phase_duration) {

        $global_duration = $global_phase_duration['duration'];
        //echo ("<br>".$i." A specific: ".$specific_phase_duration." global: ".$global_duration);
        $specific_phase_duration = ${'phase_duration_' . $i};
        if (intval($specific_phase_duration) < 0) {
          // sepcific duration is not set, apply global duration
          ${$phase_duration_ . $i} = intval($global_duration);
        }
        $i++;
        if ($i > 5) {
          // safety
          break;
        }
      } // end foreach
    } else {
      // set rescue fallback defaults if necessary (db global values not set)
      for ($i = 0; $i < 5; $i++) {
        $specific_phase_duration = ${'phase_duration_' . $i};
        if ($specific_phase_duration < 0) {
          // sepcific duration is not set, apply global duration
          ${'phase_duration_' . $i} = $this->converters->global_default_phase_duration; // default duration value for every phase if globals are not set
        }
      } // end foreach
    }

    $stmt = $this->db->query('UPDATE ' . $this->db->au_topics . ' SET phase_duration_0 = :phase_duration_0, phase_duration_1 = :phase_duration_1, phase_duration_2 = :phase_duration_2, phase_duration_3 = :phase_duration_3, phase_duration_4 = :phase_duration_4, name = :name, description_internal = :description_internal , description_public = :description_public, status = :status, last_update = NOW(), updater_id = :updater_id, order_importance = :order_importance' . $extra_query . ' WHERE id = :topic_id');

    // bind all VALUES

    $this->db->bind(':name', $this->crypt->encrypt($name));
    $this->db->bind(':status', $status);
    $this->db->bind(':phase_duration_0', $phase_duration_0);
    $this->db->bind(':phase_duration_1', $phase_duration_1);
    $this->db->bind(':phase_duration_2', $phase_duration_2);
    $this->db->bind(':phase_duration_3', $phase_duration_3);
    $this->db->bind(':phase_duration_4', $phase_duration_4);

    if ($phase_id > -1) {
      $this->db->bind(':phase_id', $phase_id); // phase id
    }
    if ($room_id > 0) {
      $this->db->bind(':room_id', $room_id); // room id
    }

    $this->db->bind(':description_public', $this->crypt->encrypt($description_public));
    $this->db->bind(':description_internal', $this->crypt->encrypt($description_internal));
    $this->db->bind(':topic_id', $topic_id);
    $this->db->bind(':order_importance', $order_importance); // order parameter
    $this->db->bind(':updater_id', $updater_id); // id of the user doing the update (i.e. admin)

    $err = false; // set error variable to false

    try {
      $action = $this->db->execute(); // do the query

    } catch (Exception $e) {

      $err = true;
    }

    if (!$err) {
      $this->syslog->addSystemEvent(0, "Edited topic (#" . $topic_id . ") " . $name, 0, "", 1);
      $returnvalue['success'] = true; // set return value to false
      $returnvalue['error_code'] = 0; // error code - db error
      $returnvalue['data'] = 1; // returned data
      $returnvalue['count'] = 1; // returned count of datasets

      return $returnvalue;


    } else {
      //$this->syslog->addSystemEvent(1, "Error editing topic ".$name, 0, "", 1);
      $returnvalue['success'] = false; // set return value to false
      $returnvalue['error_code'] = 1; // error code - db error
      $returnvalue['data'] = false; // returned data
      $returnvalue['count'] = 0; // returned count of datasets

      return $returnvalue;
    }

  }// end function editTopic()


  public function setTopicStatus($topic_id, $status, $updater_id = 0)
  {
    /* edits a topic and returns number of rows if successful, accepts the above parameters, all parameters are mandatory
     status = status of topic (0=inactive, 1=active, 2=suspended, 3=reported, 4=archived 5= in review)
     updater_id is the id of the topic that commits the update (i.E. admin )
    */
    $topic_id = $this->converters->checkTopicId($topic_id); // autoconvert id
    $updater_id = $this->converters->checkUserId($updater_id); // autoconvert id
    $status = intval($status);

    $stmt = $this->db->query('UPDATE ' . $this->db->au_topics . ' SET status= :status, last_update= NOW(), updater_id= :updater_id WHERE id= :topic_id');
    // bind all VALUES
    $this->db->bind(':status', $status);
    $this->db->bind(':updater_id', $updater_id); // id of the user doing the update (i.e. admin)

    $this->db->bind(':topic_id', $topic_id); // topic that is updated

    $err = false; // set error variable to false

    try {
      $action = $this->db->execute(); // do the query

    } catch (Exception $e) {

      $err = true;
    }
    if (!$err) {
      $this->syslog->addSystemEvent(0, "Topic status changed " . $topic_id . " by " . $updater_id, 0, "", 1);
      $returnvalue['success'] = true; // set return value to false
      $returnvalue['error_code'] = 0; // error code - db error
      $returnvalue['data'] = 1; // returned data
      $returnvalue['count'] = intval($this->db->rowCount()); // returned count of datasets

      return $returnvalue;
    } else {
      //$this->syslog->addSystemEvent(1, "Error changing status of topic ".$topic_id." by ".$updater_id, 0, "", 1);
      $returnvalue['success'] = false; // set return value to false
      $returnvalue['error_code'] = 1; // error code - db error
      $returnvalue['data'] = false; // returned data
      $returnvalue['count'] = 0; // returned count of datasets

      return $returnvalue;
    }
  }// end function

  public function setTopicProperty($topic_id, $property, $propvalue, $updater_id = 0)
  {
    /* edits a topic and returns number of rows if successful, accepts the above parameters, all parameters are mandatory
     property = name of db field
     propvalue = value
     updater_id is the id of the user that commits the update (i.E. admin )
    */

    $topic_id = $this->converters->checkTopicId($topic_id); // autoconvert id
    $updater_id = $this->converters->checkUserId($updater_id); // autoconvert id

    // sanitize
    $property = trim($property);

    // When the phase changes through the generic setter, reset the phase countdown
    // start. Only reset on an actual change so unrelated updates don't restart it.
    $phase_start_query = "";
    if ($property === 'phase_id') {
      $current_phase = $this->getTopicPhase($topic_id);
      $current_phase_id = ($current_phase['success'] && $current_phase['data'] !== false)
        ? intval($current_phase['data'])
        : -1;
      if (intval($propvalue) !== $current_phase_id) {
        $phase_start_query = ", phase_start= NOW()";
      }
    }

    $stmt = $this->db->query('UPDATE ' . $this->db->au_topics . ' SET ' . $property . '= :propvalue, last_update= NOW()' . $phase_start_query . ', updater_id= :updater_id WHERE id= :topic_id');
    // bind all VALUES
    $this->db->bind(':propvalue', $propvalue);
    $this->db->bind(':updater_id', $updater_id); // id of the user doing the update (i.e. admin)

    $this->db->bind(':topic_id', $topic_id); // topic that is updated

    $err = false; // set error variable to false

    try {
      $action = $this->db->execute(); // do the query

    } catch (Exception $e) {

      $err = true;
    }
    if (!$err) {
      $this->syslog->addSystemEvent(0, "Topic property " . $property . " changed for #" . $topic_id . " to " . $propvalue . " by " . $updater_id, 0, "", 1);
      $returnvalue['success'] = true; // set return value to false
      $returnvalue['error_code'] = 0; // error code - db error
      $returnvalue['data'] = 1; // returned data
      $returnvalue['count'] = intval($this->db->rowCount()); // returned count of datasets

      return $returnvalue;

    } else {
      //$this->syslog->addSystemEvent(1, "Error changing topic property ".$property." for #".$topic_id." to ".$propvalue." by ".$updater_id, 0, "", 1);
      $returnvalue['success'] = false; // set return value to false
      $returnvalue['error_code'] = 1; // error code - db error
      $returnvalue['data'] = false; // returned data
      $returnvalue['count'] = 0; // returned count of datasets

      return $returnvalue;
    }
  }// end function

  public function removeDelegationsTopic($topic_id)
  {
    // removes all delegations for a certain topic (topic_id)
    $topic_id = $this->converters->checkTopicId($topic_id); // checks topic id and converts topic id to db topic id if necessary (when topic hash id was passed)

    $stmt = $this->db->query('DELETE FROM ' . $this->db->au_delegation . ' WHERE topic_id = :id');
    $this->db->bind(':id', $topic_id);
    $err = false;
    try {
      $action = $this->db->execute(); // do the query

    } catch (Exception $e) {

      $err = true;
    }
    if (!$err) {
      $this->syslog->addSystemEvent(0, "Delegations for topic deleted, id=" . $topic_id . "", 0, "", 1);
      //check for action
      // remove delegations and remove associations with this topic

      $returnvalue['success'] = true; // set return value to false
      $returnvalue['error_code'] = 0; // error code - db error
      $returnvalue['data'] = 1; // returned data
      $returnvalue['count'] = intval($this->db->rowCount()); // returned count of datasets

      return $returnvalue;
    } else {
      //$this->syslog->addSystemEvent(1, "Error deleting delegations for topic with id ".$topic_id, 0, "", 1);
      $returnvalue['success'] = false; // set return value to false
      $returnvalue['error_code'] = 1; // error code - db error
      $returnvalue['data'] = false; // returned data
      $returnvalue['count'] = 0; // returned count of datasets

      return $returnvalue;
    }
  }

  public function removeAllIdeasFromTopic($topic_id)
  {
    /* removes all associations of all ideas from a defined topic
     */
    $topic_id = $this->converters->checkTopicId($topic_id); // checks topic id and converts topic id to db topic id if necessary (when topic hash id was passed)

    $stmt = $this->db->query('DELETE FROM ' . $this->db->au_rel_topics_ideas . ' WHERE topic_id = :topic_id');
    $this->db->bind(':topic_id', $topic_id); // bind topic id

    $err = false;
    try {
      $topics = $this->db->resultSet();

    } catch (Exception $e) {
      error_log('Error occurred while deleting all ideas from topic: ' . $e->getMessage()); // display error
      $err = true;
      $returnvalue['success'] = false; // set return value
      $returnvalue['error_code'] = 1; // error code
      $returnvalue['data'] = false; // returned data
      $returnvalue['count'] = 0; // returned count of datasets

      return $returnvalue;
    }
    $returnvalue['success'] = true; // set return value
    $returnvalue['error_code'] = 0; // error code
    $returnvalue['data'] = 1; // returned data
    $returnvalue['count'] = 1; // returned count of datasets

    return $returnvalue;

  }// end function

  public function deleteTopic($topic_id, $updater_id = 0)
  {
    /* deletes topic, cleans up and returns the number of rows (int) accepts top id or topic hash id //

    */
    $topic_id = $this->converters->checkTopicId($topic_id); // checks topic id and converts topic id to db topic id if necessary (when topic hash id was passed)

    $stmt = $this->db->query('DELETE FROM ' . $this->db->au_topics . ' WHERE id = :id');
    $this->db->bind(':id', $topic_id);
    $err = false;
    try {
      $action = $this->db->execute(); // do the query

    } catch (Exception $e) {

      $err = true;
    }
    if (!$err) {
      $this->syslog->addSystemEvent(0, "Topic deleted, id=" . $topic_id . " by " . $updater_id, 0, "", 1);

      // remove delegations and remove associations with this topic
      $this->removeAllIdeasFromTopic($topic_id);
      $this->removeDelegationsTopic($topic_id);

      $returnvalue['success'] = true; // set return value to false
      $returnvalue['error_code'] = 0; // error code - db error
      $returnvalue['data'] = 1; // returned data
      $returnvalue['count'] = intval($this->db->rowCount()); // returned count of datasets

      return $returnvalue;
    } else {
      //$this->syslog->addSystemEvent(1, "Error deleting topic with id ".$topic_id." by ".$updater_id, 0, "", 1);
      $returnvalue['success'] = false; // set return value to false
      $returnvalue['error_code'] = 1; // error code - db error
      $returnvalue['data'] = false; // returned data
      $returnvalue['count'] = 0; // returned count of datasets

      return $returnvalue;
    }

  }// end function

} // end class
