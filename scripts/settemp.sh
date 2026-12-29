#!/bin/bash
if [ -f /run/lock/schedule-status.txt ]; then
	if [[ $(< /run/lock/schedule-status.txt) == "1" ]]; then
		echo $1 > /run/lock/set-temp.txt
	fi
fi
