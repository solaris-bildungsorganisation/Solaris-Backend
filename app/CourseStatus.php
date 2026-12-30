<?php

namespace App;

enum CourseStatus: string
{
    case Draft = 'draft';
    case InReview = 'in_review';
    case Approved = 'approved';
    case Published = 'published';
    case Suspended = 'suspended';
    case Archived = 'archived';
}
