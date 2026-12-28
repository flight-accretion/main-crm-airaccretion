# Policy-review knowledge items: approval list

Source: the 65 items with `requires_policy_review=true` in the 115 Drive files read on 2026-12-25. All are `faq_policy` items. The key column is the start of the item's `n8n_website:` key; search for it on `/admin/ai-knowledge`.

These items can be approved on the review page only after a real Drive sync has imported them. That sync is currently blocked by the Drive credentials.

**What the recommendations mean:**

* **Approve:** a stable, non-commercial fact quoted from the website.
* **Confirm first:** an operational, medical or commercial commitment. The named owner (Ops or Owner) confirms that it is current, then approves.
* **Decide conflict:** items contradict each other; keep one version.
* **Reject:** must not be said by the AI.

Approval never makes an item authoritative for price or availability.

Totals: Approve 36, Reject 2, Confirm first 24, Decide conflict 3. The 16 identical air-ambulance delay disclaimers are counted individually.

| # | Key | Page | Title | Recommendation | Reason |
|---|---|---|---|---|---|
| 1 | `189ce0b93dae` | /air-ambulance/air-ambulance-in-agra.php | IMPORTANT INFORMATION | **Approve** | Generic delay disclaimer (identical on 16 air-ambulance pages). |
| 2 | `d0665f448e93` | /private-jet-mumbai.php | CAN I TRAVEL WITH MY PET ON A PRIVATE JET? | **Reject** | Unconditional pet promise conflicts with #33 (notice and certificates required). |
| 3 | `cb4ec2836b06` | /private-jet-mumbai.php | WHICH AIRPORT DO PRIVATE JETS USE IN MUMBAI? | **Approve** | Stable airport fact. |
| 4 | `43706521abc9` | /private-jet-mumbai.php | HOW MUCH NOTICE IS NEEDED TO CHARTER A PRIVATE JET IN MUMBAI? | **Confirm first** | "Departures within a few hours" is an operational commitment; Ops to confirm. |
| 5 | `4c2c790398f4` | /helicopter-joy-ride-in-mumbai.php | FREQUENTLY ASKED QUESTIONS: HELICOPTER RIDE IN MUMBAI | **Approve** | Route description already says ATC and weather decide the final route. |
| 6 | `7babde69afc8` | /sightseeing-plane-ride-surat.php | What are the timings for a private plane ride in Surat? | **Confirm first** | Slot hours 11 AM–4 PM; Ops to confirm current timings. |
| 7 | `0e9033a03d62` | /air-ambulance/air-ambulance-in-aizawl.php | IMPORTANT INFORMATION | **Approve** | Same generic delay disclaimer as #1. |
| 8 | `2cef10de9240` | /air-ambulance/air-ambulance-in-gorakhpur.php | FREQUENTLY ASKED QUESTIONS | **Confirm first** | "Activates within 2 hours", "24 hours" and attendant rule are service commitments. |
| 9 | `4f8d5a9d4df0` | /air-ambulance/air-ambulance-in-deoghar.php | FREQUENTLY ASKED QUESTIONS | **Confirm first** | Night-landing date and doctor on board are medical/infrastructure claims. |
| 10 | `27de9b127f78` | /air-ambulance/air-ambulance-in-deoghar.php | IMPORTANT INFORMATION | **Approve** | Same generic delay disclaimer as #1. |
| 11 | `0eea17a52d32` | /bangalore-helicopter-joyride.php | HOW LONG IS THE HELICOPTER RIDE IN BANGALORE? | **Approve** | Stable product fact (30 minutes). |
| 12 | `97d821cfafae` | /bangalore-helicopter-joyride.php | HOW MANY PASSENGERS CAN FLY TOGETHER? | **Approve** | Stable product fact (5 passengers). |
| 13 | `17662e3a341f` | /bangalore-helicopter-joyride.php | WHERE DOES THE HELICOPTER RIDE OPERATE FROM? | **Confirm first** | Helipad list may change; Ops to confirm. |
| 14 | `3fc31aa44925` | /bangalore-helicopter-joyride.php | WHAT ARE THE OPERATING HOURS? | **Confirm first** | Operating hours; Ops to confirm. |
| 15 | `59a9bc8d2ba8` | /bangalore-helicopter-joyride.php | WHEN SHOULD PASSENGERS ARRIVE? | **Approve** | Consistent with T&C check-in rule (#54). |
| 16 | `c19654977340` | /air-ambulance/air-ambulance-in-dhalbhumgarh.php | DOES DHALBHUMGARH HAVE ITS OWN AIRSTRIP FOR AIR AMBULANCE PICKUP? | **Confirm first** | Airfield status changes over time; Ops to confirm. |
| 17 | `653fc1a44272` | /air-ambulance/air-ambulance-in-dhalbhumgarh.php | WHICH HOSPITALS DO PATIENTS GET TRANSFERRED TO FROM DHALBHUMGARH? | **Approve** | Phrased as "most commonly"; no commitment. |
| 18 | `65f6eae2e48e` | /air-ambulance/air-ambulance-in-dhalbhumgarh.php | HOW FAST CAN AN AIR AMBULANCE BE ARRANGED FROM DHALBHUMGARH? | **Confirm first** | 2-hour activation commitment. |
| 19 | `f457a4bddcf2` | /air-ambulance/air-ambulance-in-dhalbhumgarh.php | CAN A FAMILY MEMBER TRAVEL WITH THE PATIENT? | **Confirm first** | Attendant policy; Ops to confirm. |
| 20 | `4d53e15292ca` | /air-ambulance/air-ambulance-in-jaipur.php | DOCUMENTS REQUIRED TO BOOK | **Decide conflict** | Lists a vaccination certificate that #46 and #59 do not: confirm one current documents list. |
| 21 | `5eb0146766af` | /air-ambulance/air-ambulance-in-jaipur.php | IMPORTANT INFORMATION | **Approve** | Same generic delay disclaimer as #1. |
| 22 | `75eb8981bee5` | /air-ambulance/air-ambulance-in-chennai.php | IMPORTANT INFORMATION | **Approve** | Same generic delay disclaimer as #1. |
| 23 | `fc276ce4c845` | /air-ambulance/air-ambulance-in-chandigarh.php | IMPORTANT INFORMATION | **Approve** | Same generic delay disclaimer as #1. |
| 24 | `ea0f5f0bdf1e` | /air-ambulance/air-ambulance-in-agatti.php | IMPORTANT INFORMATION | **Approve** | Same generic delay disclaimer as #1. |
| 25 | `d6c0cb0b8d8f` | /air-ambulance/air-ambulance-in-bhubaneswar.php | IMPORTANT INFORMATION | **Approve** | Same generic delay disclaimer as #1. |
| 26 | `c777ecb20f5a` | /hotairballoontour.php | HOW LONG DOES A HOT AIR BALLOON RIDE LAST? | **Approve** | Stable duration description. |
| 27 | `7b40b8c43fd9` | /hotairballoontour.php | WHAT IS THE BEST TIME OF YEAR FOR A HOT AIR BALLOON RIDE IN INDIA? | **Approve** | Seasonal guidance, no commitment. |
| 28 | `a6ed39155ffe` | /hotairballoontour.php | CAN I BOOK A HOT AIR BALLOON RIDE FOR A SPECIAL OCCASION? | **Approve** | General, no commitment. |
| 29 | `a6899f88183b` | /hotairballoontour.php | WHAT SHOULD I WEAR FOR A HOT AIR BALLOON RIDE? | **Approve** | General advice. |
| 30 | `d7e971aaca77` | /private-helicopter-service-india.php | HOW MANY PASSENGERS CAN A MULTI ENGINE HELICOPTER CARRY? | **Confirm first** | Aircraft capacities depend on fleet availability; Ops to confirm. |
| 31 | `537553a0bfe5` | /private-helicopter-service-india.php | WHAT IS THE DIFFERENCE BETWEEN A SINGLE ENGINE AND A MULTI ENGINE HELI | **Confirm first** | "Single engine up to 7" vs #30 "EC 135/AS355N up to 6": confirm figures. |
| 32 | `8023ca387dc1` | /private-jets-in-india.php | WHAT IS THE BAGGAGE ALLOWANCE ON A PRIVATE JET? | **Confirm first** | Baggage allowance figures; Ops to confirm. |
| 33 | `5b1b72271804` | /private-jets-in-india.php | CAN I TAKE MY PET ON A PRIVATE JET? | **Approve** | Conditional pet policy (keep this, reject #2). |
| 34 | `c54dfc81eccc` | /private-jets-in-india.php | WHAT DOCUMENTS DO I NEED TO FLY PRIVATE IN INDIA? | **Approve** | Standard ID requirements. |
| 35 | `115c84316de9` | /private-jets-in-india.php | WHICH AIRPORT DO PRIVATE JETS USE IN KOLKATA? | **Approve** | Stable airport fact. |
| 36 | `77e45be94aad` | /air-ambulance/air-ambulance-in-dibrugarh.php | FREQUENTLY ASKED QUESTIONS | **Confirm first** | 2-hour activation and hospital pickup commitments. |
| 37 | `cef01ddcc35e` | /air-ambulance/air-ambulance-in-bhopal.php | IMPORTANT INFORMATION | **Approve** | Same generic delay disclaimer as #1. |
| 38 | `ea0bdc6d0c0f` | /air-ambulance/air-ambulance-in-deesa.php | DOES DEESA HAVE ITS OWN AIRPORT FOR AIR AMBULANCE FLIGHTS? | **Confirm first** | Airport status (IAF base) can change; Ops to confirm. |
| 39 | `c8c34a5df17e` | /air-ambulance/air-ambulance-in-deesa.php | CAN AN ATTENDANT TRAVEL WITH THE PATIENT? | **Confirm first** | Attendant policy; Ops to confirm. |
| 40 | `cc5a2f3daadd` | /air-ambulance/air-ambulance-in-deesa.php | IS THE AIRCRAFT ICU-EQUIPPED? | **Confirm first** | Medical equipment and doctor on board: medical claim. |
| 41 | `d5eae31f6b96` | /air-ambulance/air-ambulance-in-deesa.php | IMPORTANT INFORMATION | **Approve** | Same generic delay disclaimer as #1. |
| 42 | `a7291a6e43d4` | /speed-boat-from-mumbai.php | FREQUENTLY ASKED QUESTIONS | **Confirm first** | "Waits up to 2 hours" is a service commitment; Ops to confirm. |
| 43 | `8875b284a981` | /air-ambulance/air-ambulance-in-gwalior.php | IMPORTANT INFORMATION | **Approve** | Same generic delay disclaimer as #1. |
| 44 | `b35fd46ec840` | /sail-yacht-chennai.php | DOCUMENTS REQUIRED — PLEASE READ THIS CAREFULLY | **Confirm first** | Port document rules; confirm current Chennai Port requirements. |
| 45 | `2b50f0c44c86` | /private-helicopter-charter-india.php | CAN I BOOK A SHORT LOCAL FLIGHT ON THIS PAGE? | **Approve** | Navigational, no commitment. |
| 46 | `162f061363f2` | /air-ambulance/air-ambulance-in-allahabad.php | DOCUMENTS REQUIRED TO BOOK | **Decide conflict** | Documents list differs from #20. |
| 47 | `b2da5240fa34` | /air-ambulance/air-ambulance-in-allahabad.php | IMPORTANT INFORMATION | **Approve** | Same generic delay disclaimer as #1. |
| 48 | `60187b603488` | /air-ambulance/air-ambulance-in-bhavnagar.php | IMPORTANT INFORMATION | **Approve** | Same generic delay disclaimer as #1. |
| 49 | `b28454d6f995` | /air-ambulance/air-ambulance-in-hyderabad.php | HOW FAST CAN AN AIR AMBULANCE REACH ME IN HYDERABAD? | **Confirm first** | 2-hour activation commitment. |
| 50 | `a42705ecd9d3` | /air-ambulance/air-ambulance-in-hyderabad.php | WHICH AIRPORT DOES THE AIR AMBULANCE USE IN HYDERABAD? | **Approve** | Stable airport fact. |
| 51 | `5cb929097393` | /air-ambulance/air-ambulance-in-hyderabad.php | CAN I BOOK AN AIR AMBULANCE DIRECTLY FROM A HOSPITAL LIKE APOLLO, YASH | **Confirm first** | Hospital ICU pickup is a service commitment. |
| 52 | `d5c091d3e219` | /air-ambulance/air-ambulance-in-hyderabad.php | IS A DOCTOR PRESENT ON THE FLIGHT? | **Confirm first** | "Every flight has a doctor": medical claim. |
| 53 | `d4ab97255ba3` | /air-ambulance/air-ambulance-in-hyderabad.php | IMPORTANT INFORMATION | **Approve** | Same generic delay disclaimer as #1. |
| 54 | `f1b4e0620e0c` | /terms&condition.php | CHECK IN | **Approve** | Published terms and conditions (check-in). |
| 55 | `10ae5dafb45d` | /terms&condition.php | NO SHOW | **Confirm first** | No-show / no-refund rule is a commercial policy: Owner approval. |
| 56 | `99c19f78d2ca` | /terms&condition.php | NO ENTRY | **Approve** | Published terms (denied boarding). |
| 57 | `ea07437a4b59` | /terms&condition.php | REGULATIONS | **Approve** | Published terms (regulations). |
| 58 | `065578facca4` | /air-ambulance/air-ambulance-in-ahmedabad.php | IMPORTANT INFORMATION | **Approve** | Same generic delay disclaimer as #1. |
| 59 | `c981c9e50780` | /air-ambulance/air-ambulance-in-guwahati.php | DOCUMENTS REQUIRED TO BOOK | **Decide conflict** | Documents list differs from #20. |
| 60 | `8aaa46aad749` | /air-ambulance/air-ambulance-in-guwahati.php | FREQUENTLY ASKED QUESTIONS | **Confirm first** | 24×7 and 2-hour activation commitments. |
| 61 | `005f7a4f1e97` | /air-ambulance/air-ambulance-in-guwahati.php | IMPORTANT INFORMATION | **Approve** | Same generic delay disclaimer as #1. |
| 62 | `cdc40bbd0b5d` | /chardham-yatra-by-helicopter-package.php | IS CHAR DHAM HELICOPTER YATRA SAFE FOR SENIOR CITIZENS? | **Reject** | Safety assurance for senior citizens must come from a person, not the AI. |
| 63 | `172f7e972687` | /chardham-yatra-by-helicopter-package.php | WHAT IS THE LUGGAGE LIMIT? | **Confirm first** | Luggage limits (5 kg / 2 kg); Ops to confirm for the coming season. |
| 64 | `0f665452a985` | /chardham-yatra-by-helicopter-package.php | WHAT DOCUMENTS DO I NEED TO CARRY? | **Approve** | Standard ID and registration requirement. |
| 65 | `7f613f0e9f47` | /chardham-yatra-by-helicopter-package.php | WHEN ARE THE CHAR DHAM TEMPLES OPEN? | **Approve** | Already says exact dates are announced each year. |
